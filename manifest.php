<?php
return [
    'pluginVersion' => 'v1.0.5',
    'pluginName' => 'zenX Automatic Category Images',
    'pluginDescription' => 'Category image audit and automatic assignment for Zen Cart: finds categories with no image, a broken image file, or a shared image; preview-first (dry-run) bulk assignment of the best product image in each category (subcategories optional) with manufacturer-logo fallback; per-category manual pick from product images and logos; batched apply with progress; full audit log with undo of any batch; stale thumbnail cache clearing. Image files are never modified and existing category images are never replaced unless overwrite is explicitly chosen. Encapsulated, no core edits.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v200', 'v201', 'v210', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.0.5 2026-12-30: direct-access guards on plugin PHP files (typing a plugin file URL now shows Illegal Access instead of a server error). v1.0.4 2026-12-23: Zen Cart 2.0.0-2.2.3 compatibility: installer configuration key/group writes wrapped for 2.0.0 (no ScriptedInstallHelpers) and 2.0.1 (string-title addConfigurationGroup signature). No settings or data changes. v1.0.3 2026-12-21: admin layout cleanup — sticky apply bar with unsaved-tick warning on Preview and Apply; v1.0.2 2026-12-20: fix double-escaped admin URLs (&amp;amp;) that made Manual pick, tabs and form actions reload the Audit tab. v1.0.1 2026-12-20: fix broken preview thumbnails in admin (catalog image URL base). v1.0.0 2026-12-20: initial release.',
    'github_repo' => '',
    'pluginGroups' => [],
    'removesOldVersions' => true,
];
