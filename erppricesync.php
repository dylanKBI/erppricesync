<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

class ErpPriceSync extends Module
{
    public function __construct()
    {
        $this->name = 'erppricesync';
        $this->tab = 'pricing_promotion';
        $this->version = '1.0.0';
        $this->author = 'Dylan HEYRAUD';
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = 'ERP Prix Specifiques';
        $this->description = 'Synchronise les prix ERP avec regroupement par costLevel';
    }

    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        // Créer la table de mapping client × produit → costLevel (pour historique et debug)
        $sql = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'customer_costlevel` (
            `id_customer_costlevel` INT(11) AUTO_INCREMENT PRIMARY KEY,
            `id_customer` INT(11) NOT NULL,
            `id_product` INT(11) NOT NULL,
            `costlevel_designation` VARCHAR(100) NOT NULL,
            `id_group` INT(11) NOT NULL,
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            UNIQUE KEY `customer_product` (`id_customer`, `id_product`),
            KEY `id_customer` (`id_customer`),
            KEY `id_product` (`id_product`),
            KEY `id_group` (`id_group`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8';

        if (!Db::getInstance()->execute($sql)) {
            return false;
        }

        Configuration::updateValue('ERPPRICESYNC_LAST_SYNC', '');

        return true;
    }

    public function uninstall()
    {
        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'customer_costlevel`');
        Configuration::deleteByName('ERPPRICESYNC_LAST_SYNC');
        return parent::uninstall();
    }

    // -------------------------------------------------------------------------
    // INTERFACE ADMIN
    // -------------------------------------------------------------------------

    public function getContent()
    {
        $this->context->controller->addCSS($this->_path . 'views/css/admin.css');

        $output = '';

        if (Tools::isSubmit('syncPrices')) {
            $output .= $this->runSync();
            $output .= $this->renderStats();
            $output .= $this->renderCronSection();
            $output .= $this->renderForm();
            return $output;
        }

        if (Tools::isSubmit('cleanPrices')) {
            $output .= $this->cleanOldPrices();
        }

        $output .= $this->renderStats();
        $output .= $this->renderLoadingOverlay();
        $output .= $this->renderCronSection();
        $output .= $this->renderForm();

        return $output;
    }

    // -------------------------------------------------------------------------
    // SYNCHRONISATION
    // -------------------------------------------------------------------------

    private function runSync()
    {
        if (!file_exists(_PS_MODULE_DIR_ . 'erpsync/classes/ErpApiClient.php')) {
            return $this->displayError('Le module ErpSync doit etre installe.');
        }

        require_once(_PS_MODULE_DIR_ . 'erpsync/classes/ErpApiClient.php');

        $api = new ErpApiClient(
            Configuration::get('ERP_API_URL'),
            Configuration::get('ERP_USERNAME'),
            Configuration::get('ERP_PASSWORD'),
            Configuration::get('ERP_SECRET')
        );

        $stats = [
            'clients'         => 0,
            'groups_created'  => 0,
            'prices_created'  => 0,
            'mappings_created'=> 0,
            'errors'          => 0,
            'error_details'   => [],
        ];

        // Structure : [costLevel][id_product][reduction] = true (pour détecter les doublons)
        $costLevelPrices = [];
        
        // Structure : [costLevel] = id_group
        $costLevelGroups = [];

        // Structure : [id_customer][id_product] = costLevel
        $customerMappings = [];

        // Récupérer tous les clients avec code ERP
        $customers = Db::getInstance()->executeS(
            'SELECT c.id_customer, c.email, ce.code_client_erp'
            . ' FROM `' . _DB_PREFIX_ . 'customer` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'customer_erp` ce ON c.id_customer = ce.id_customer'
            . ' WHERE c.active = 1 AND c.deleted = 0'
        );

        $idShop = (int)Context::getContext()->shop->id;

        // PHASE 1 : Collecter les données
        foreach ($customers as $customer) {
            try {
                $page = 1;
                while (true) {
                    $response = $api->getArticles($customer['code_client_erp'], $page, 100);
                    if (empty($response['data'])) {
                        break;
                    }

                    foreach ($response['data'] as $article) {
                        $idProduct = (int)Db::getInstance()->getValue(
                            'SELECT id_product FROM `' . _DB_PREFIX_ . 'erp_mapping`'
                            . ' WHERE erp_code = "' . pSQL($article['code']) . '"'
                        );

                        if (!$idProduct) {
                            continue;
                        }

                        $prixPublic = (float)$article['prixPublic'];
                        $prixFinal  = (float)$article['prixFinal'];
                        $costLevel  = isset($article['costlevelDesignation']) ? trim($article['costlevelDesignation']) : '';

                        if ($prixFinal >= $prixPublic || $prixFinal <= 0 || empty($costLevel)) {
                            continue;
                        }

                        $reduction = round($prixPublic - $prixFinal, 2);

                        // Enregistrer ce prix pour ce costLevel + produit
                        if (!isset($costLevelPrices[$costLevel])) {
                            $costLevelPrices[$costLevel] = [];
                        }
                        if (!isset($costLevelPrices[$costLevel][$idProduct])) {
                            $costLevelPrices[$costLevel][$idProduct] = $reduction;
                        }

                        // Mapper client → produit → costLevel
                        if (!isset($customerMappings[$customer['id_customer']])) {
                            $customerMappings[$customer['id_customer']] = [];
                        }
                        $customerMappings[$customer['id_customer']][$idProduct] = $costLevel;
                    }

                    if (!isset($response['pagination']['pages']) || $page >= $response['pagination']['pages']) {
                        break;
                    }
                    $page++;
                }

                $stats['clients']++;

            } catch (Exception $e) {
                $stats['errors']++;
                $stats['error_details'][] = [
                    'code'    => $customer['email'],
                    'message' => $e->getMessage(),
                ];
            }
        }

        // PHASE 2 : Créer les groupes par costLevel
        foreach (array_keys($costLevelPrices) as $costLevel) {
            $idGroup = $this->getOrCreateCostLevelGroup($costLevel);
            $costLevelGroups[$costLevel] = $idGroup;
            if ($idGroup) {
                $stats['groups_created']++;
            }
        }

        // PHASE 3 : Nettoyer les anciens prix
        $this->cleanOldGroupPrices($costLevelGroups);

        // PHASE 4 : Créer les prix spécifiques (costLevel × produit)
        foreach ($costLevelPrices as $costLevel => $products) {
            $idGroup = $costLevelGroups[$costLevel];
            if (!$idGroup) {
                continue;
            }

            foreach ($products as $idProduct => $reduction) {
                $sp = new SpecificPrice();
                $sp->id_product = $idProduct;
                $sp->id_shop = $idShop;
                $sp->id_cart = 0;
                $sp->id_shop_group = 0;
                $sp->id_currency = 0;
                $sp->id_country = 0;
                $sp->id_group = $idGroup;
                $sp->id_customer = 0;
                $sp->id_product_attribute = 0;
                $sp->price = -1;
                $sp->from_quantity = 1;
                $sp->reduction = $reduction;
                $sp->reduction_tax = 0;  // 0 = HT, 1 = TTC
                $sp->reduction_type = 'amount';
                $sp->from = '0000-00-00 00:00:00';
                $sp->to = '0000-00-00 00:00:00';

                if ($sp->add()) {
                    $stats['prices_created']++;
                }
            }
        }

        // PHASE 5 : Créer les mappings et ajouter les clients aux groupes
        Db::getInstance()->execute('TRUNCATE TABLE `' . _DB_PREFIX_ . 'customer_costlevel`');
        
        // Récupérer tous les groupes uniques par client
        $customerGroups = []; // [id_customer] => [id_group1, id_group2, ...]
        
        foreach ($customerMappings as $idCustomer => $products) {
            if (!isset($customerGroups[$idCustomer])) {
                $customerGroups[$idCustomer] = [];
            }
            
            foreach ($products as $idProduct => $costLevel) {
                $idGroup = isset($costLevelGroups[$costLevel]) ? $costLevelGroups[$costLevel] : 0;
                if (!$idGroup) {
                    continue;
                }

                // Stocker le mapping dans la table (pour historique)
                Db::getInstance()->insert('customer_costlevel', [
                    'id_customer'          => (int)$idCustomer,
                    'id_product'           => (int)$idProduct,
                    'costlevel_designation'=> pSQL($costLevel),
                    'id_group'             => (int)$idGroup,
                    'date_add'             => date('Y-m-d H:i:s'),
                    'date_upd'             => date('Y-m-d H:i:s'),
                ]);
                $stats['mappings_created']++;
                
                // Collecter les groupes uniques pour ce client
                if (!in_array($idGroup, $customerGroups[$idCustomer])) {
                    $customerGroups[$idCustomer][] = $idGroup;
                }
            }
        }

        // PHASE 6 : Ajouter réellement les clients aux groupes dans ps_customer_group
        foreach ($customerGroups as $idCustomer => $groupIds) {
            $customer = new Customer($idCustomer);
            if (!Validate::isLoadedObject($customer)) {
                continue;
            }
            
            // Récupérer les groupes actuels du client
            $currentGroups = $customer->getGroups();
            
            // Ajouter les nouveaux groupes costLevel
            $allGroups = array_unique(array_merge($currentGroups, $groupIds));
            
            // Mettre à jour les groupes du client
            $customer->cleanGroups();
            $customer->addGroups($allGroups);
            
            // IMPORTANT : Définir le groupe par défaut comme un groupe costLevel
            // pour que PrestaShop l'utilise en priorité
            if (!empty($groupIds)) {
                $customer->id_default_group = $groupIds[0]; // Premier groupe costLevel
                $customer->update();
            }
        }

        // Configurer la priorité des prix spécifiques : id_group avant id_customer
        Configuration::updateValue('PS_GROUP_FEATURE_ACTIVE', 1);
        Configuration::updateValue('PS_SPECIFIC_PRICE_PRIORITIES', 'id_shop;id_currency;id_country;id_group');

        Configuration::updateValue('ERPPRICESYNC_LAST_SYNC', date('Y-m-d H:i:s'));

        return $this->renderSyncResult($stats);
    }

    private function getOrCreateCostLevelGroup($costLevel)
    {
        // Chercher si le groupe existe déjà
        $idGroup = Db::getInstance()->getValue(
            'SELECT id_group FROM `' . _DB_PREFIX_ . 'group_lang`'
            . ' WHERE name = "' . pSQL($costLevel) . '"'
        );

        if ($idGroup) {
            return (int)$idGroup;
        }

        // Créer le groupe
        $group = new Group();
        $group->reduction           = 0;
        $group->price_display_method = 1;  // 1 = HT (tax excluded), 0 = TTC
        $group->show_prices         = 1;

        foreach (Language::getLanguages(false) as $lang) {
            $group->name[$lang['id_lang']] = $costLevel;
        }

        if ($group->add()) {
            $idGroup = (int)$group->id;

            // Activer tous les modules autorisés pour ce groupe
            // Par défaut PrestaShop désactive les modules pour les nouveaux groupes
            $modules = Db::getInstance()->executeS(
                'SELECT id_module FROM `' . _DB_PREFIX_ . 'module`'
            );
            foreach ($modules as $module) {
                Db::getInstance()->execute(
                    'INSERT IGNORE INTO `' . _DB_PREFIX_ . 'module_group`
                     (id_module, id_shop, id_group)
                     VALUES (' . (int)$module['id_module'] . ', ' . (int)Context::getContext()->shop->id . ', ' . $idGroup . ')'
                );
            }

            return $idGroup;
        }

        return 0;
    }

    private function cleanOldGroupPrices($costLevelGroups)
    {
        // Supprimer seulement les prix des groupes costLevel gérés par ce module
        $groupIds = array_values($costLevelGroups);
        if (empty($groupIds)) {
            return;
        }

        $groupIdsStr = implode(',', array_map('intval', $groupIds));
        Db::getInstance()->execute(
            'DELETE FROM `' . _DB_PREFIX_ . 'specific_price`'
            . ' WHERE id_group IN (' . $groupIdsStr . ')'
        );
    }

    private function cleanOldPrices()
    {
        // Récupérer tous les groupes costLevel
        $costLevelGroups = Db::getInstance()->executeS(
            'SELECT DISTINCT id_group FROM `' . _DB_PREFIX_ . 'customer_costlevel`'
        );

        // Supprimer les prix spécifiques de ces groupes
        foreach ($costLevelGroups as $row) {
            Db::getInstance()->execute(
                'DELETE FROM `' . _DB_PREFIX_ . 'specific_price`'
                . ' WHERE id_group = ' . (int)$row['id_group']
            );
        }

        // Retirer les clients de ces groupes
        $customers = Db::getInstance()->executeS(
            'SELECT DISTINCT id_customer FROM `' . _DB_PREFIX_ . 'customer_costlevel`'
        );

        foreach ($customers as $row) {
            $customer = new Customer((int)$row['id_customer']);
            if (Validate::isLoadedObject($customer)) {
                $currentGroups = $customer->getGroups();
                $groupsToRemove = array_column($costLevelGroups, 'id_group');
                $newGroups = array_diff($currentGroups, $groupsToRemove);
                
                if (count($newGroups) !== count($currentGroups)) {
                    $customer->cleanGroups();
                    $customer->addGroups($newGroups);
                }
            }
        }

        // Vider la table de mapping
        Db::getInstance()->execute('TRUNCATE TABLE `' . _DB_PREFIX_ . 'customer_costlevel`');

        return $this->displayConfirmation('Prix specifiques nettoyes et clients retires des groupes costLevel.');
    }

    // -------------------------------------------------------------------------
    // RENDU
    // -------------------------------------------------------------------------

    private function renderSyncResult($stats)
    {
        $html = '<div class="erp-panel">';
        $html .= '<div class="erp-panel-header">';
        $html .= '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.5"><path d="M20 6L9 17l-5-5"/></svg>';
        $html .= '<div><h3>Synchronisation terminee</h3>';
        $html .= '<div class="erp-header-sub">' . date('d/m/Y a H:i:s') . ' &mdash; ' . $stats['clients'] . ' client(s) traite(s)</div>';
        $html .= '</div></div>';

        $html .= '<div class="erp-stats-grid">';
        $html .= '<div class="erp-stat-box erp-stat-created"><div class="erp-stat-number">' . $stats['groups_created'] . '</div><div class="erp-stat-label">Groupes costLevel</div></div>';
        $html .= '<div class="erp-stat-box erp-stat-updated"><div class="erp-stat-number">' . $stats['prices_created'] . '</div><div class="erp-stat-label">Prix crees</div></div>';
        $html .= '<div class="erp-stat-box"><div class="erp-stat-number" style="color:#3B3A3A">' . $stats['mappings_created'] . '</div><div class="erp-stat-label">Mappings clients</div></div>';
        $html .= '<div class="erp-stat-box erp-stat-errors"><div class="erp-stat-number">' . $stats['errors'] . '</div><div class="erp-stat-label">Erreurs</div></div>';
        $html .= '</div>';

        $html .= '<div class="erp-section">';
        $html .= '<div class="erp-cron-tip" style="margin:0">';
        $html .= '<strong>Optimisation par costLevel</strong>';
        $html .= '<ul>';
        $html .= '<li>Les clients partageant le meme <code style="background:#2d3a44;padding:1px 5px;border-radius:3px;font-size:12px;color:#a8dde8">costlevelDesignation</code> sont regroupes automatiquement.</li>';
        $html .= '<li>Cela reduit drastiquement le nombre de prix specifiques en base de donnees.</li>';
        $html .= '<li>Les prix s\'affichent uniquement quand le client est connecte.</li>';
        $html .= '</ul>';
        $html .= '</div></div>';

        if ($stats['errors'] > 0 && !empty($stats['error_details'])) {
            $html .= '<div class="erp-section">';
            $html .= '<p class="erp-section-title" style="color:#e74c3c">Erreurs</p>';
            foreach ($stats['error_details'] as $err) {
                $html .= '<div class="erp-error-item">';
                $html .= '<strong>' . htmlspecialchars($err['code']) . '</strong> &mdash; ' . htmlspecialchars($err['message']);
                $html .= '</div>';
            }
            $html .= '</div>';
        }

        $html .= '<div class="erp-footer">';
        $html .= '<span>ERP Prix Specifiques v1.0.0 &mdash; Dylan HEYRAUD</span>';
        $html .= '<span>' . $stats['prices_created'] . ' prix — ' . $stats['mappings_created'] . ' mappings</span>';
        $html .= '</div>';
        $html .= '</div>';

        return $html;
    }

    private function renderStats()
    {
        $nbClients = (int)Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'customer_erp`'
        );

        $nbGroups = (int)Db::getInstance()->getValue(
            'SELECT COUNT(DISTINCT id_group) FROM `' . _DB_PREFIX_ . 'customer_costlevel`'
        );

        // Compter seulement les prix des groupes costLevel
        $costLevelGroupIds = Db::getInstance()->executeS(
            'SELECT DISTINCT id_group FROM `' . _DB_PREFIX_ . 'customer_costlevel`'
        );
        
        $nbPrices = 0;
        if (!empty($costLevelGroupIds)) {
            $groupIds = implode(',', array_map(function($row) { return (int)$row['id_group']; }, $costLevelGroupIds));
            $nbPrices = (int)Db::getInstance()->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'specific_price`'
                . ' WHERE id_group IN (' . $groupIds . ')'
            );
        }

        $lastSync = Configuration::get('ERPPRICESYNC_LAST_SYNC');

        $html = '<div class="panel"><div class="panel-heading"><i class="icon-time"></i> Etat actuel</div>';
        $html .= '<div class="panel-body" style="display:flex;gap:32px;flex-wrap:wrap;font-size:14px;color:#3B3A3A">';
        $html .= '<span><strong style="color:#57D9EB">' . $nbClients . '</strong> clients avec code ERP</span>';
        $html .= '<span><strong style="color:#e67e22">' . $nbGroups . '</strong> groupes costLevel actifs</span>';
        $html .= '<span><strong style="color:#27ae60">' . $nbPrices . '</strong> prix specifiques en base</span>';
        $html .= '<span><strong style="color:#aaa">' . ($lastSync ? date('d/m/Y H:i', strtotime($lastSync)) : 'Jamais') . '</strong> derniere sync</span>';
        $html .= '</div></div>';

        return $html;
    }

    private function renderLoadingOverlay()
    {
        $html = <<<'HTML'
        <div id="erpOverlay">
            <div class="erp-loading-card">
                <div class="erp-spinner"></div>
                <p class="erp-loading-title">Synchronisation en cours...</p>
                <p class="erp-loading-sub">Analyse des costLevels ERP et regroupement intelligent.<br>Merci de patienter, cela peut prendre quelques minutes.</p>
                <div class="erp-bar-track"><div class="erp-bar-fill"></div></div>
            </div>
        </div>
        <script type="text/javascript">
        document.addEventListener('DOMContentLoaded', function() {
            var btnSync = document.querySelector('button[name="syncPrices"]');
            if (btnSync) {
                btnSync.addEventListener('click', function() {
                    document.getElementById('erpOverlay').className = 'erp-active';
                });
            }
            var btnClean = document.querySelector('button[name="cleanPrices"]');
            if (btnClean) {
                btnClean.addEventListener('click', function() {
                    var overlay = document.getElementById('erpOverlay');
                    overlay.querySelector('.erp-loading-title').textContent = 'Nettoyage en cours...';
                    overlay.querySelector('.erp-loading-sub').textContent = 'Suppression des prix specifiques et mappings.';
                    overlay.className = 'erp-active';
                });
            }
        });
        </script>
HTML;
        return $html;
    }

    private function renderCronSection()
    {
        $html = '<div class="erp-cron-panel">';
        $html .= '<div class="erp-cron-header">';
        $html .= '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>';
        $html .= '<h4>Automatisation &mdash; Tache CRON</h4>';
        $html .= '</div><div class="erp-cron-body">';

        $html .= '<div class="erp-cron-step"><div class="erp-step-num">1</div>';
        $html .= '<div class="erp-step-content">';
        $html .= '<p class="erp-step-title">Commande a configurer</p>';
        $html .= '<div class="erp-code-block"><span class="erp-code-text" id="cronPriceCmd">0 3 * * * php /chemin/absolu/vers/modules/erppricesync/cron.php</span>';
        $html .= '<button class="erp-copy-btn" onclick="erpCopyPrice(\'cronPriceCmd\',this)">Copier</button></div>';
        $html .= '</div></div>';

        $html .= '<div class="erp-cron-tip"><strong>Conseils</strong><ul>';
        $html .= '<li>Lancez ErpSync (produits) <strong>avant</strong> ErpPriceSync (prix).</li>';
        $html .= '<li>Le regroupement par costLevel reduit le nombre de prix en base.</li>';
        $html .= '<li>Verifiez les logs apres la premiere execution.</li>';
        $html .= '</ul></div>';

        $html .= '</div></div>';

        $html .= '<script type="text/javascript">
        function erpCopyPrice(id, btn) {
            var text = document.getElementById(id).textContent;
            navigator.clipboard.writeText(text).then(function() {
                var orig = btn.textContent;
                btn.textContent = "Copie !";
                btn.style.color = "#27ae60";
                setTimeout(function() { btn.textContent = orig; btn.style.color = ""; }, 1600);
            });
        }
        </script>';

        return $html;
    }

    private function renderForm()
    {
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->submit_action = 'submitErpPrice';
        $helper->fields_value = [];

        return $helper->generateForm([[
            'form' => [
                'legend'      => ['title' => 'Actions'],
                'description' => 'Les clients avec le meme costlevelDesignation sont automatiquement regroupes pour optimiser la base de donnees.',
                'input'       => [],
                'submit'      => ['title' => 'Enregistrer'],
                'buttons'     => [
                    [
                        'type'  => 'submit',
                        'name'  => 'syncPrices',
                        'title' => 'Synchroniser les prix maintenant',
                        'class' => 'btn btn-primary btn-lg pull-right',
                        'icon'  => 'process-icon-refresh',
                    ],
                    [
                        'type'  => 'submit',
                        'name'  => 'cleanPrices',
                        'title' => 'Nettoyer les prix',
                        'class' => 'btn btn-danger pull-right',
                        'icon'  => 'process-icon-delete',
                    ],
                ],
            ],
        ]]);
    }
}
