<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Automatic Category Images installer (v1.0.2).
 * Creates the audit-log table, Configuration > zenX Automatic Category
 * Images settings, and the Catalog > zenX Automatic Category Images page.
 * Uninstall deregisters the page and removes settings; the audit log is
 * retained so assignment history (and undo data) is never destroyed.
 * Category images themselves are never touched by install/uninstall.
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys/
     *  addConfigurationGroup) arrived in Zen Cart 2.0.1, and
     *  addConfigurationGroup took (string $title, array $properties) there
     *  before switching to (array $properties) in 2.1. These wrappers use
     *  the core helpers when present (either signature) and do the same
     *  work directly on 2.0.0. */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $exists = $db->Execute("SELECT configuration_id FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION, $data);
    }

    private function zenxDeleteConfigurationKeys(array $keys): void
    {
        if (method_exists($this, 'deleteConfigurationKeys')) {
            $this->deleteConfigurationKeys($keys);
            return;
        }
        if (empty($keys)) return;
        global $db;
        $list = implode("','", array_map(static fn ($v) => $db->prepare_input((string)$v), $keys));
        $db->Execute("DELETE FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key IN ('" . $list . "')");
    }

    private function zenxAddConfigurationGroup(array $properties): int
    {
        global $db;
        $title = (string)($properties['configuration_group_title'] ?? '');
        if ($title !== '') {
            $exists = $db->Execute("SELECT configuration_group_id FROM " . TABLE_CONFIGURATION_GROUP
                . " WHERE configuration_group_title = '" . $db->prepare_input($title) . "' LIMIT 1");
            if (!$exists->EOF) return (int)$exists->fields['configuration_group_id'];
        }
        if (empty($properties['sort_order'])) {
            // Zen Cart 2.0.1's helper fatals fixing up an empty sort_order
            // (double WHERE in its UPDATE); supply one so it never tries.
            $max = $db->Execute("SELECT COALESCE(MAX(configuration_group_id), 0) + 1 AS nxt FROM " . TABLE_CONFIGURATION_GROUP);
            $properties['sort_order'] = (int)$max->fields['nxt'];
        }
        if (method_exists($this, 'addConfigurationGroup')) {
            $method = new ReflectionMethod($this, 'addConfigurationGroup');
            $params = $method->getParameters();
            $firstType = !empty($params) ? $params[0]->getType() : null;
            if (count($params) >= 2 || ($firstType instanceof ReflectionNamedType && $firstType->getName() === 'string')) {
                // Zen Cart 2.0.1 signature: (string $group_title, array $properties)
                return (int)$this->addConfigurationGroup($title, $properties);
            }
            return (int)$this->addConfigurationGroup($properties);
        }
        $data = [];
        foreach (['configuration_group_title', 'configuration_group_description', 'sort_order', 'visible'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform(TABLE_CONFIGURATION_GROUP, $data);
        $groupId = (int)$db->insert_ID();
        if (empty($properties['sort_order']) && $groupId > 0) {
            $db->Execute("UPDATE " . TABLE_CONFIGURATION_GROUP . " SET sort_order = " . $groupId
                . " WHERE configuration_group_id = " . $groupId);
        }
        return $groupId;
    }
    private function createTables(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_auto_cat_image_log (
            log_id int(11) NOT NULL AUTO_INCREMENT,
            batch_id varchar(40) NOT NULL DEFAULT '',
            categories_id int(11) NOT NULL DEFAULT 0,
            previous_image varchar(255) DEFAULT NULL,
            new_image varchar(255) DEFAULT NULL,
            source_type varchar(30) NOT NULL DEFAULT 'product',
            source_id int(11) NOT NULL DEFAULT 0,
            action varchar(20) NOT NULL DEFAULT 'apply',
            admin_id int(11) NOT NULL DEFAULT 0,
            date_added datetime DEFAULT NULL,
            undone_at datetime DEFAULT NULL,
            undone_by int(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (log_id),
            KEY idx_batch (batch_id),
            KEY idx_category (categories_id),
            KEY idx_date (date_added)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    }

    private function installSettings(): void
    {
        $groupId = $this->zenxAddConfigurationGroup([
            'configuration_group_title' => 'zenX Automatic Category Images',
            'configuration_group_description' => 'Category image audit, automatic assignment, manual pick and undo',
            'visible' => 1,
        ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        $settings = [
            'ZENX_AUTO_CAT_IMG_ENABLED' => ['Automatic Category Images Enabled', 'true', 'Master switch. When off, the audit and preview still work but nothing can be applied.', $bool],
            'ZENX_AUTO_CAT_IMG_DEFAULT_MODE' => ['Default Apply Mode', 'fix_broken', 'fill_missing = only categories with no image. fix_broken = also replace image paths whose file is missing. overwrite = replace existing images too (only when you choose it).', "zen_cfg_select_option(['fill_missing', 'fix_broken', 'overwrite'], "],
            'ZENX_AUTO_CAT_IMG_INCLUDE_SUBCATS' => ['Include Subcategories', 'true', 'Look for product images and manufacturer logos in subcategories too, not just products directly in the category.', $bool],
            'ZENX_AUTO_CAT_IMG_PREFER' => ['Prefer Product Image or Logo', 'product', 'product = best product image first. logo = main manufacturer logo first.', "zen_cfg_select_option(['product', 'logo'], "],
            'ZENX_AUTO_CAT_IMG_LOGO_FALLBACK' => ['Manufacturer Logo Fallback', 'true', 'If the preferred source has nothing usable, fall back to the other (product image / manufacturer logo).', $bool],
            'ZENX_AUTO_CAT_IMG_SKIP_EMPTY' => ['Skip Empty Categories', 'true', 'Skip categories with no active products and no subcategories during bulk preview/apply.', $bool],
            'ZENX_AUTO_CAT_IMG_ACTIVE_ONLY' => ['Active Categories Only', 'true', 'Bulk preview/apply only considers categories that are switched on.', $bool],
            'ZENX_AUTO_CAT_IMG_BATCH_SIZE' => ['Apply Batch Size', '50', 'Categories applied per batch chunk, with progress shown between chunks (1-500).', null],
            'ZENX_AUTO_CAT_IMG_PLACEHOLDER_PATTERNS' => ['Placeholder Image Patterns', 'nopicture,no-picture,no_picture,picture-coming,coming-soon,placeholder,noimage,no-image', 'Comma-separated filename fragments that mark a placeholder product image. Placeholders are never proposed as a category image.', null],
        ];
        $sort = 1;
        foreach ($settings as $key => [$title, $default, $description, $setFunction]) {
            $properties = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $description,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ];
            if ($setFunction !== null) {
                $properties['set_function'] = $setFunction;
            }
            $this->zenxAddConfigurationKey($key, $properties);
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('zenxAutomaticCategoryImages')) {
                zen_register_admin_page('zenxAutomaticCategoryImages', 'BOX_ZENX_AUTOMATIC_CATEGORY_IMAGES',
                    'FILENAME_ZENX_AUTOMATIC_CATEGORY_IMAGES', '', 'catalog', 'Y', 38);
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('zenxAutomaticCategoryImages','BOX_ZENX_AUTOMATIC_CATEGORY_IMAGES',"
                . "'FILENAME_ZENX_AUTOMATIC_CATEGORY_IMAGES','','catalog','Y',38)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key)"
            . " VALUES (1, 'zenxAutomaticCategoryImages')");
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key)"
            . " VALUES (2, 'zenxAutomaticCategoryImages')");
    }

    protected function executeInstall()
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeInstall();
    }

    protected function executeUpgrade($oldVersion = null)
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeUpgrade($oldVersion);
    }

    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['zenxAutomaticCategoryImages']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key = 'zenxAutomaticCategoryImages'");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key = 'zenxAutomaticCategoryImages'");
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'ZENX_AUTO_CAT_IMG_%'");
        $db->Execute("DELETE FROM " . $groupTable . " WHERE configuration_group_title = 'zenX Automatic Category Images'");
        // Audit-log table retained intentionally; see README purge SQL.
        parent::executeUninstall();
    }
}
