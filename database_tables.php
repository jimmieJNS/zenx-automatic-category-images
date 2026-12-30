<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
if (!defined('FILENAME_ZENX_AUTOMATIC_CATEGORY_IMAGES')) define('FILENAME_ZENX_AUTOMATIC_CATEGORY_IMAGES', 'zenx_automatic_category_images');
if (!defined('TABLE_ZENX_AUTO_CAT_IMAGE_LOG')) define('TABLE_ZENX_AUTO_CAT_IMAGE_LOG', DB_PREFIX . 'zenx_auto_cat_image_log');
