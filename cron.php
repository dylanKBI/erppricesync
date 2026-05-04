<?php
/**
 * CRON ErpPriceSync - Synchronisation automatique avec regroupement costLevel
 * Commande : php /chemin/vers/modules/erppricesync/cron.php
 */

require_once(dirname(__FILE__) . '/../../config/config.inc.php');
require_once(dirname(__FILE__) . '/../erpsync/classes/ErpApiClient.php');

echo "=== ERP Prix Specifiques - CRON (costLevel) ===\n";
echo date('Y-m-d H:i:s') . "\n\n";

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
];

// Structures de données
$costLevelPrices = [];
$costLevelGroups = [];
$customerMappings = [];

// Récupérer les clients
$customers = Db::getInstance()->executeS(
    'SELECT c.id_customer, c.email, ce.code_client_erp'
    . ' FROM ' . _DB_PREFIX_ . 'customer c'
    . ' INNER JOIN ' . _DB_PREFIX_ . 'customer_erp ce ON c.id_customer = ce.id_customer'
    . ' WHERE c.active = 1 AND c.deleted = 0'
);

$idShop = (int)Context::getContext()->shop->id;

echo "Phase 1 : Collecte des donnees ERP...\n";

foreach ($customers as $customer) {
    echo "  Client {$customer['email']}...\n";
    
    try {
        $page = 1;
        while (true) {
            $response = $api->getArticles($customer['code_client_erp'], $page, 100);
            if (empty($response['data'])) {
                break;
            }

            foreach ($response['data'] as $article) {
                $idProduct = (int)Db::getInstance()->getValue(
                    'SELECT id_product FROM ' . _DB_PREFIX_ . 'erp_mapping'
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

                if (!isset($costLevelPrices[$costLevel])) {
                    $costLevelPrices[$costLevel] = [];
                }
                if (!isset($costLevelPrices[$costLevel][$idProduct])) {
                    $costLevelPrices[$costLevel][$idProduct] = $reduction;
                }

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
        echo "  Erreur : " . $e->getMessage() . "\n";
        $stats['errors']++;
    }
}

echo "\nPhase 2 : Creation des groupes costLevel...\n";

foreach (array_keys($costLevelPrices) as $costLevel) {
    // Chercher si le groupe existe
    $idGroup = Db::getInstance()->getValue(
        'SELECT id_group FROM ' . _DB_PREFIX_ . 'group_lang'
        . ' WHERE name = "' . pSQL($costLevel) . '"'
    );

    if (!$idGroup) {
        // Créer le groupe
        $group = new Group();
        $group->reduction = 0;
        $group->price_display_method = 0;
        $group->show_prices = 1;

        foreach (Language::getLanguages(false) as $lang) {
            $group->name[$lang['id_lang']] = $costLevel;
        }

        if ($group->add()) {
            $idGroup = $group->id;
            $stats['groups_created']++;
            echo "  Groupe cree : $costLevel (id=$idGroup)\n";
        }
    }

    $costLevelGroups[$costLevel] = (int)$idGroup;
}

echo "\nPhase 3 : Nettoyage des anciens prix...\n";

$groupIds = array_values($costLevelGroups);
if (!empty($groupIds)) {
    $groupIdsStr = implode(',', array_map('intval', $groupIds));
    Db::getInstance()->execute(
        'DELETE FROM ' . _DB_PREFIX_ . 'specific_price WHERE id_group IN (' . $groupIdsStr . ')'
    );
}

echo "\nPhase 4 : Creation des prix specifiques...\n";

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
        $sp->reduction_tax = 1;
        $sp->reduction_type = 'amount';
        $sp->from = '0000-00-00 00:00:00';
        $sp->to = '0000-00-00 00:00:00';

        if ($sp->add()) {
            $stats['prices_created']++;
        }
    }
}

echo "  {$stats['prices_created']} prix crees\n";

echo "\nPhase 5 : Creation des mappings et ajout aux groupes...\n";

Db::getInstance()->execute('TRUNCATE TABLE ' . _DB_PREFIX_ . 'customer_costlevel');

// Collecter les groupes uniques par client
$customerGroups = [];

foreach ($customerMappings as $idCustomer => $products) {
    if (!isset($customerGroups[$idCustomer])) {
        $customerGroups[$idCustomer] = [];
    }
    
    foreach ($products as $idProduct => $costLevel) {
        $idGroup = isset($costLevelGroups[$costLevel]) ? $costLevelGroups[$costLevel] : 0;
        if (!$idGroup) {
            continue;
        }

        Db::getInstance()->insert('customer_costlevel', [
            'id_customer'           => (int)$idCustomer,
            'id_product'            => (int)$idProduct,
            'costlevel_designation' => pSQL($costLevel),
            'id_group'              => (int)$idGroup,
            'date_add'              => date('Y-m-d H:i:s'),
            'date_upd'              => date('Y-m-d H:i:s'),
        ]);
        $stats['mappings_created']++;
        
        if (!in_array($idGroup, $customerGroups[$idCustomer])) {
            $customerGroups[$idCustomer][] = $idGroup;
        }
    }
}

echo "  {$stats['mappings_created']} mappings crees\n";

echo "\nPhase 6 : Ajout des clients aux groupes...\n";

foreach ($customerGroups as $idCustomer => $groupIds) {
    $customer = new Customer($idCustomer);
    if (!Validate::isLoadedObject($customer)) {
        continue;
    }
    
    $currentGroups = $customer->getGroups();
    $allGroups = array_unique(array_merge($currentGroups, $groupIds));
    
    $customer->cleanGroups();
    $customer->addGroups($allGroups);
    
    // Définir le groupe par défaut comme un groupe costLevel
    if (!empty($groupIds)) {
        $customer->id_default_group = $groupIds[0];
        $customer->update();
    }
    
    echo "  Client $idCustomer : " . count($groupIds) . " groupes ajoutes\n";
}

// Configurer la priorité des prix
Configuration::updateValue('PS_GROUP_FEATURE_ACTIVE', 1);
Configuration::updateValue('PS_SPECIFIC_PRICE_PRIORITIES', 'id_shop;id_currency;id_country;id_group');

Configuration::updateValue('ERPPRICESYNC_LAST_SYNC', date('Y-m-d H:i:s'));

echo "\n=== Resultats ===\n";
echo "Clients traites : {$stats['clients']}\n";
echo "Groupes crees : {$stats['groups_created']}\n";
echo "Prix crees : {$stats['prices_created']}\n";
echo "Mappings crees : {$stats['mappings_created']}\n";
echo "Erreurs : {$stats['errors']}\n";
echo "Termine a " . date('Y-m-d H:i:s') . "\n";

exit($stats['errors'] > 0 ? 1 : 0);
