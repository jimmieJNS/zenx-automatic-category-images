<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Automatic Category Images — core manager (v1.0.2).
 *
 * Clean-room original zenX code. Audits category images (missing / broken /
 * shared), proposes the best product image (or manufacturer logo) for a
 * category, applies assignments in batches with a full audit log, and can
 * undo a batch, restoring the previous categories_image values.
 *
 * Safety rules baked in:
 *  - Image FILES are never created, modified, moved or deleted. Assigning a
 *    category an existing product/logo image path only changes the
 *    categories_image column, so shared filenames stay safe.
 *  - Existing category images are never replaced unless the caller
 *    explicitly chooses the "overwrite" mode (or a manual pick).
 *  - Placeholder product images ("no picture available" and friends) are
 *    never proposed.
 *  - Every apply is logged with the previous value; undo restores it, and
 *    refuses to clobber a value somebody changed in the meantime.
 *  - Stale Image Handler (bmz_cache) thumbnails for the old and new image
 *    are cleared so the new tile shows immediately.
 */
class ZenxAutomaticCategoryImagesManager
{
    public const VERSION = 'v1.0.5';
    public const MODES = ['fill_missing', 'fix_broken', 'overwrite'];

    /** @var array<int,array>|null categories keyed by id, loaded once per request */
    private static $cats = null;
    /** @var array<int,int[]>|null parent id => child ids */
    private static $children = null;
    /** @var array<string,int[]>|null image path => category ids using it */
    private static $imageUsers = null;

    public static function e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }

    public static function dbPrefix(): string
    {
        return defined('DB_PREFIX') ? DB_PREFIX : '';
    }

    public static function logTable(): string
    {
        return self::dbPrefix() . 'zenx_auto_cat_image_log';
    }

    public static function setting(string $key, string $default = ''): string
    {
        return defined($key) ? (string)constant($key) : $default;
    }

    public static function enabled(string $key, bool $default = true): bool
    {
        if (!defined($key)) {
            return $default;
        }
        $v = strtolower(trim((string)constant($key)));
        return in_array($v, ['true', '1', 'yes', 'on'], true);
    }

    public static function intSetting(string $key, int $default, int $min, int $max): int
    {
        $v = defined($key) ? (int)constant($key) : $default;
        return max($min, min($max, $v));
    }

    public static function isEnabled(): bool
    {
        return self::enabled('ZENX_AUTO_CAT_IMG_ENABLED', true);
    }

    /** Default options from settings; callers may override per run. */
    public static function defaultOptions(): array
    {
        $mode = self::setting('ZENX_AUTO_CAT_IMG_DEFAULT_MODE', 'fix_broken');
        if (!in_array($mode, self::MODES, true)) {
            $mode = 'fix_broken';
        }
        $prefer = self::setting('ZENX_AUTO_CAT_IMG_PREFER', 'product');
        if (!in_array($prefer, ['product', 'logo'], true)) {
            $prefer = 'product';
        }
        return [
            'mode' => $mode,
            'include_subcategories' => self::enabled('ZENX_AUTO_CAT_IMG_INCLUDE_SUBCATS', true),
            'prefer' => $prefer,
            'logo_fallback' => self::enabled('ZENX_AUTO_CAT_IMG_LOGO_FALLBACK', true),
            'skip_empty' => self::enabled('ZENX_AUTO_CAT_IMG_SKIP_EMPTY', true),
            'active_only' => self::enabled('ZENX_AUTO_CAT_IMG_ACTIVE_ONLY', true),
            'batch_size' => self::intSetting('ZENX_AUTO_CAT_IMG_BATCH_SIZE', 50, 1, 500),
        ];
    }

    public static function ensureTables(): void
    {
        global $db;
        $db->Execute("CREATE TABLE IF NOT EXISTS " . self::logTable() . " (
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

    // ---------------------------------------------------------------- images

    /** Normalise a stored image value to a path relative to images/. */
    public static function normalizeImage($image): string
    {
        $image = trim(str_replace('\\', '/', (string)$image));
        $image = ltrim($image, '/');
        if (stripos($image, 'images/') === 0) {
            $image = substr($image, 7);
        }
        return $image;
    }

    public static function imagesFsDir(): string
    {
        if (defined('DIR_FS_CATALOG_IMAGES') && is_dir(DIR_FS_CATALOG_IMAGES)) {
            return rtrim(DIR_FS_CATALOG_IMAGES, '/') . '/';
        }
        if (defined('DIR_FS_CATALOG')) {
            return rtrim(DIR_FS_CATALOG, '/') . '/images/';
        }
        return 'images/';
    }

    public static function catalogFsDir(): string
    {
        if (defined('DIR_FS_CATALOG')) {
            return rtrim(DIR_FS_CATALOG, '/') . '/';
        }
        return dirname(rtrim(self::imagesFsDir(), '/')) . '/';
    }

    public static function imageFileExists(string $image): bool
    {
        $image = self::normalizeImage($image);
        if ($image === '' || strpos($image, '..') !== false) {
            return false;
        }
        return is_file(self::imagesFsDir() . $image);
    }

    public static function imageUrl(string $image): string
    {
        $image = self::normalizeImage($image);
        // These are CATALOG images (products / categories / manufacturer
        // logos). In admin, DIR_WS_IMAGES is 'images/' relative to the
        // admin folder, so it points at admin/images/... and every preview
        // 404s. Core admin uses DIR_WS_CATALOG_IMAGES for catalog images.
        if (defined('DIR_WS_CATALOG_IMAGES')) {
            $base = DIR_WS_CATALOG_IMAGES;
        } elseif (defined('DIR_WS_CATALOG')) {
            $base = DIR_WS_CATALOG . 'images/';
        } else {
            $base = 'images/';
        }
        $parts = array_map('rawurlencode', explode('/', $image));
        return rtrim($base, '/') . '/' . implode('/', $parts);
    }

    /** Placeholder patterns (comma separated substrings, case-insensitive). */
    public static function placeholderPatterns(): array
    {
        $raw = self::setting(
            'ZENX_AUTO_CAT_IMG_PLACEHOLDER_PATTERNS',
            'nopicture,no-picture,no_picture,picture-coming,coming-soon,placeholder,noimage,no-image'
        );
        $out = [];
        foreach (explode(',', $raw) as $p) {
            $p = strtolower(trim($p));
            if ($p !== '') {
                $out[] = $p;
            }
        }
        return $out;
    }

    public static function isPlaceholder(string $image): bool
    {
        $base = strtolower(basename(self::normalizeImage($image)));
        foreach (self::placeholderPatterns() as $pattern) {
            if (strpos($base, $pattern) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Clear stale bmz_cache thumbnails for one image path.
     * Cached names flatten the path (slash to dash, dots removed, lowercase)
     * and live in a subfolder keyed by the first character of that flattened
     * name, e.g. categories/Moldings.jpg -> bmz_cache/c/categories-moldingsjpg.image.*.jpg
     * Returns the number of cache files removed. Only cache files are touched.
     */
    public static function clearBmzCache(string $image): int
    {
        $image = self::normalizeImage($image);
        if ($image === '') {
            return 0;
        }
        $flat = strtolower(str_replace(['/', '.'], ['-', ''], $image));
        $cacheRoot = self::catalogFsDir() . 'bmz_cache/';
        if (!is_dir($cacheRoot)) {
            return 0;
        }
        $removed = 0;
        $letterDir = $cacheRoot . $flat[0] . '/';
        $dirs = is_dir($letterDir) ? [$letterDir] : (glob($cacheRoot . '*', GLOB_ONLYDIR) ?: []);
        foreach ($dirs as $dir) {
            $matches = glob(rtrim($dir, '/') . '/' . $flat . '.image.*') ?: [];
            foreach ($matches as $file) {
                if (is_file($file) && @unlink($file)) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    // ------------------------------------------------------------ categories

    /** All categories keyed by id: id, parent_id, status, image, name. */
    public static function categories(): array
    {
        if (self::$cats !== null) {
            return self::$cats;
        }
        global $db;
        $lang = (int)($_SESSION['languages_id'] ?? 1);
        if ($lang <= 0) {
            $lang = 1;
        }
        self::$cats = [];
        self::$children = [];
        self::$imageUsers = [];
        $r = $db->Execute("SELECT c.categories_id, c.parent_id, c.categories_status,"
            . " c.categories_image, cd.categories_name FROM " . TABLE_CATEGORIES . " c"
            . " LEFT JOIN " . TABLE_CATEGORIES_DESCRIPTION . " cd"
            . " ON cd.categories_id = c.categories_id AND cd.language_id = $lang");
        while (!$r->EOF) {
            $id = (int)$r->fields['categories_id'];
            $image = self::normalizeImage($r->fields['categories_image'] ?? '');
            self::$cats[$id] = [
                'id' => $id,
                'parent_id' => (int)$r->fields['parent_id'],
                'status' => (int)$r->fields['categories_status'],
                'image' => $image,
                'name' => (string)($r->fields['categories_name'] ?? ('#' . $id)),
            ];
            self::$children[(int)$r->fields['parent_id']][] = $id;
            if ($image !== '') {
                self::$imageUsers[$image][] = $id;
            }
            $r->MoveNext();
        }
        return self::$cats;
    }

    public static function category(int $id): ?array
    {
        $cats = self::categories();
        return $cats[$id] ?? null;
    }

    /** @return int[] child category ids */
    public static function childIds(int $id): array
    {
        self::categories();
        return self::$children[$id] ?? [];
    }

    /** @return int[] the category plus all descendant ids */
    public static function descendantIds(int $id, bool $includeSelf = true): array
    {
        self::categories();
        $out = $includeSelf ? [$id] : [];
        $stack = self::$children[$id] ?? [];
        $seen = [$id => true];
        while ($stack) {
            $cur = array_pop($stack);
            if (isset($seen[$cur])) {
                continue;
            }
            $seen[$cur] = true;
            $out[] = $cur;
            foreach (self::$children[$cur] ?? [] as $child) {
                $stack[] = $child;
            }
        }
        return $out;
    }

    public static function categoryPath(int $id): string
    {
        $cats = self::categories();
        $names = [];
        $cur = $id;
        $guard = 0;
        while ($cur > 0 && isset($cats[$cur]) && $guard++ < 30) {
            array_unshift($names, $cats[$cur]['name']);
            $cur = $cats[$cur]['parent_id'];
        }
        return implode(' > ', $names);
    }

    /** How many categories reference this exact image path. */
    public static function imageCategoryUseCount(string $image): int
    {
        self::categories();
        $image = self::normalizeImage($image);
        return isset(self::$imageUsers[$image]) ? count(self::$imageUsers[$image]) : 0;
    }

    /** State of a category's current image: missing|broken|shared|ok */
    public static function imageState(array $cat): string
    {
        if ($cat['image'] === '') {
            return 'missing';
        }
        if (!self::imageFileExists($cat['image'])) {
            return 'broken';
        }
        if (self::imageCategoryUseCount($cat['image']) > 1) {
            return 'shared';
        }
        return 'ok';
    }

    /** Direct active-product counts per category (one query). */
    public static function directProductCounts(): array
    {
        global $db;
        $counts = [];
        $r = $db->Execute("SELECT ptc.categories_id, COUNT(*) AS c FROM "
            . TABLE_PRODUCTS_TO_CATEGORIES . " ptc JOIN " . TABLE_PRODUCTS
            . " p ON p.products_id = ptc.products_id WHERE p.products_status = 1"
            . " GROUP BY ptc.categories_id");
        while (!$r->EOF) {
            $counts[(int)$r->fields['categories_id']] = (int)$r->fields['c'];
            $r->MoveNext();
        }
        return $counts;
    }

    /** Headline audit numbers for the stats cards. */
    public static function auditStats(): array
    {
        $cats = self::categories();
        $stats = [
            'total' => count($cats), 'active' => 0, 'with_image' => 0,
            'missing' => 0, 'missing_active' => 0, 'broken' => 0,
            'broken_active' => 0, 'shared_files' => 0, 'shared_categories' => 0,
            'ok' => 0,
        ];
        foreach ($cats as $cat) {
            if ($cat['status'] === 1) {
                $stats['active']++;
            }
            $state = self::imageState($cat);
            if ($cat['image'] !== '') {
                $stats['with_image']++;
            }
            if ($state === 'missing') {
                $stats['missing']++;
                if ($cat['status'] === 1) {
                    $stats['missing_active']++;
                }
            } elseif ($state === 'broken') {
                $stats['broken']++;
                if ($cat['status'] === 1) {
                    $stats['broken_active']++;
                }
            } elseif ($state === 'ok') {
                $stats['ok']++;
            }
        }
        self::categories();
        foreach (self::$imageUsers as $ids) {
            if (count($ids) > 1) {
                $stats['shared_files']++;
                $stats['shared_categories'] += count($ids);
            }
        }
        $stats['coverage_pct'] = $stats['active'] > 0
            ? round(100 * ($stats['active'] - $stats['missing_active'] - $stats['broken_active']) / $stats['active'], 1)
            : 100.0;
        return $stats;
    }

    // ------------------------------------------------------------- proposals

    /**
     * Distinct usable product images in a category (optionally including
     * subcategories), best first. Each row: image, products_id, name, model,
     * direct (bool), uses (products sharing it in scope), width, height, score.
     */
    public static function productImageCandidates(int $catId, bool $includeSub, int $limit = 60): array
    {
        global $db;
        $scope = $includeSub ? self::descendantIds($catId) : [$catId];
        if (!$scope) {
            return [];
        }
        $in = implode(',', array_map('intval', $scope));
        $lang = (int)($_SESSION['languages_id'] ?? 1);
        if ($lang <= 0) {
            $lang = 1;
        }
        $r = $db->Execute("SELECT p.products_id, p.products_model, p.products_image,"
            . " p.manufacturers_id, ptc.categories_id, pd.products_name FROM "
            . TABLE_PRODUCTS_TO_CATEGORIES . " ptc JOIN " . TABLE_PRODUCTS
            . " p ON p.products_id = ptc.products_id"
            . " LEFT JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd"
            . " ON pd.products_id = p.products_id AND pd.language_id = $lang"
            . " WHERE ptc.categories_id IN ($in) AND p.products_status = 1"
            . " AND p.products_image IS NOT NULL AND p.products_image <> ''"
            . " ORDER BY (ptc.categories_id = $catId) DESC, p.products_id LIMIT 400");
        $byImage = [];
        while (!$r->EOF) {
            $image = self::normalizeImage($r->fields['products_image']);
            if ($image !== '' && !self::isPlaceholder($image) && self::imageFileExists($image)) {
                if (!isset($byImage[$image])) {
                    $byImage[$image] = [
                        'image' => $image,
                        'products_id' => (int)$r->fields['products_id'],
                        'name' => (string)($r->fields['products_name'] ?? ''),
                        'model' => (string)($r->fields['products_model'] ?? ''),
                        'manufacturers_id' => (int)$r->fields['manufacturers_id'],
                        'direct' => (int)$r->fields['categories_id'] === $catId,
                        'uses' => 0,
                    ];
                }
                $byImage[$image]['uses']++;
                if ((int)$r->fields['categories_id'] === $catId) {
                    $byImage[$image]['direct'] = true;
                }
            }
            $r->MoveNext();
        }
        $candidates = array_values($byImage);
        foreach ($candidates as &$cand) {
            $size = @getimagesize(self::imagesFsDir() . $cand['image']);
            $cand['width'] = $size ? (int)$size[0] : 0;
            $cand['height'] = $size ? (int)$size[1] : 0;
            $cand['score'] = self::scoreCandidate($cand);
        }
        unset($cand);
        usort($candidates, static function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });
        return array_slice($candidates, 0, max(1, $limit));
    }

    private static function scoreCandidate(array $cand): float
    {
        $score = $cand['direct'] ? 1000.0 : 0.0;
        $w = max(1, (int)$cand['width']);
        $h = max(1, (int)$cand['height']);
        // Bigger (up to a point) tiles crop cleaner.
        $score += min($w, 1200) / 10 + min($h, 1200) / 10;
        // Category tiles are landscape (~4:3); reward a close aspect ratio.
        $aspect = $w / $h;
        $score += 100 - min(100, abs(log($aspect / 1.435)) * 100);
        // An image many products in the category share is representative.
        $score += min((int)$cand['uses'], 20) * 5;
        $base = strtolower(basename($cand['image']));
        if (strpos($base, 'logo') !== false || strpos($base, 'icon') !== false) {
            $score -= 60;
        }
        if (strpos($base, 'swatch') !== false) {
            $score -= 30;
        }
        if (strpos($base, 'room') !== false) {
            $score -= 10;
        }
        return $score;
    }

    /**
     * Manufacturer logos present in a category, dominant manufacturer first.
     * Each row: image, manufacturers_id, name, products (count in scope).
     */
    public static function manufacturerLogos(int $catId, bool $includeSub): array
    {
        global $db;
        $scope = $includeSub ? self::descendantIds($catId) : [$catId];
        if (!$scope) {
            return [];
        }
        $in = implode(',', array_map('intval', $scope));
        $r = $db->Execute("SELECT m.manufacturers_id, m.manufacturers_name,"
            . " m.manufacturers_image, COUNT(DISTINCT p.products_id) AS c FROM "
            . TABLE_PRODUCTS_TO_CATEGORIES . " ptc JOIN " . TABLE_PRODUCTS
            . " p ON p.products_id = ptc.products_id JOIN " . TABLE_MANUFACTURERS
            . " m ON m.manufacturers_id = p.manufacturers_id"
            . " WHERE ptc.categories_id IN ($in) AND p.products_status = 1"
            . " AND m.manufacturers_image IS NOT NULL AND m.manufacturers_image <> ''"
            . " GROUP BY m.manufacturers_id, m.manufacturers_name, m.manufacturers_image"
            . " ORDER BY c DESC, m.manufacturers_name");
        $out = [];
        while (!$r->EOF) {
            $image = self::normalizeImage($r->fields['manufacturers_image']);
            if ($image !== '' && !self::isPlaceholder($image) && self::imageFileExists($image)) {
                $out[] = [
                    'image' => $image,
                    'manufacturers_id' => (int)$r->fields['manufacturers_id'],
                    'name' => (string)$r->fields['manufacturers_name'],
                    'products' => (int)$r->fields['c'],
                ];
            }
            $r->MoveNext();
        }
        return $out;
    }

    public static function activeProductCountInScope(int $catId, bool $includeSub): int
    {
        global $db;
        $scope = $includeSub ? self::descendantIds($catId) : [$catId];
        if (!$scope) {
            return 0;
        }
        $in = implode(',', array_map('intval', $scope));
        $r = $db->Execute("SELECT COUNT(DISTINCT p.products_id) AS c FROM "
            . TABLE_PRODUCTS_TO_CATEGORIES . " ptc JOIN " . TABLE_PRODUCTS
            . " p ON p.products_id = ptc.products_id WHERE ptc.categories_id IN ($in)"
            . " AND p.products_status = 1");
        return $r->EOF ? 0 : (int)$r->fields['c'];
    }

    /**
     * Propose an image for one category under the given options.
     * Returns null when nothing usable exists, else:
     * image, source_type (product|manufacturer_logo), source_id,
     * source_name, reason.
     */
    public static function propose(int $catId, array $options): ?array
    {
        $includeSub = !empty($options['include_subcategories']);
        $prefer = ($options['prefer'] ?? 'product') === 'logo' ? 'logo' : 'product';
        $logoFallback = !empty($options['logo_fallback']);

        $productProposal = null;
        $candidates = self::productImageCandidates($catId, $includeSub, 1);
        if ($candidates) {
            $best = $candidates[0];
            $productProposal = [
                'image' => $best['image'],
                'source_type' => 'product',
                'source_id' => $best['products_id'],
                'source_name' => $best['name'] . ($best['model'] !== '' ? ' [' . $best['model'] . ']' : ''),
                'reason' => ($best['direct'] ? 'Best product image in this category' : 'Best product image in a subcategory')
                    . ($best['width'] ? ' (' . $best['width'] . 'x' . $best['height'] . ')' : ''),
            ];
        }

        $logoProposal = null;
        if ($prefer === 'logo' || $logoFallback || $productProposal === null) {
            $logos = self::manufacturerLogos($catId, $includeSub);
            if ($logos) {
                $logo = $logos[0];
                $logoProposal = [
                    'image' => $logo['image'],
                    'source_type' => 'manufacturer_logo',
                    'source_id' => $logo['manufacturers_id'],
                    'source_name' => $logo['name'],
                    'reason' => 'Logo of the main manufacturer in this category ('
                        . $logo['products'] . ' product' . ($logo['products'] === 1 ? '' : 's') . ')',
                ];
            }
        }

        if ($prefer === 'logo') {
            return $logoProposal ?? ($logoFallback ? $productProposal : null);
        }
        return $productProposal ?? ($logoFallback ? $logoProposal : null);
    }

    /** May this category be changed under the given mode? Returns reason if not. */
    public static function modeBlockReason(array $cat, string $mode): ?string
    {
        $state = self::imageState($cat);
        if ($mode === 'fill_missing' && $state !== 'missing') {
            return 'Already has an image (mode: fill missing only)';
        }
        if ($mode === 'fix_broken' && $state !== 'missing' && $state !== 'broken') {
            return 'Already has a working image (mode: fill missing + fix broken)';
        }
        return null;
    }

    /**
     * Build a dry-run preview. Writes nothing.
     * $filters: parent_id (0 = all), search, state (missing|broken|all|...)
     * Returns ['rows' => [...], 'skipped' => [reason => count], 'considered' => n]
     */
    public static function preview(array $options, array $filters, int $limit): array
    {
        $cats = self::categories();
        $mode = in_array($options['mode'] ?? '', self::MODES, true) ? $options['mode'] : 'fix_broken';
        $parentId = (int)($filters['parent_id'] ?? 0);
        $search = strtolower(trim((string)($filters['search'] ?? '')));
        $stateFilter = (string)($filters['state'] ?? 'needs_image');
        $scopeIds = null;
        if ($parentId > 0 && isset($cats[$parentId])) {
            $scopeIds = array_flip(self::descendantIds($parentId));
        }
        $rows = [];
        $skipped = [];
        $considered = 0;
        // Stable order: by path so a parent comes before its children.
        $ids = array_keys($cats);
        usort($ids, static function ($a, $b) {
            return strcmp(self::categoryPath($a), self::categoryPath($b));
        });
        foreach ($ids as $id) {
            if (count($rows) >= $limit) {
                break;
            }
            $cat = $cats[$id];
            if ($scopeIds !== null && !isset($scopeIds[$id])) {
                continue;
            }
            if (!empty($options['active_only']) && $cat['status'] !== 1) {
                continue;
            }
            if ($search !== '' && strpos(strtolower(self::categoryPath($id)), $search) === false
                && (string)$id !== $search) {
                continue;
            }
            $state = self::imageState($cat);
            if ($stateFilter === 'needs_image' && $state !== 'missing' && $state !== 'broken') {
                continue;
            }
            if (in_array($stateFilter, ['missing', 'broken', 'shared', 'ok'], true) && $state !== $stateFilter) {
                continue;
            }
            $considered++;
            $block = self::modeBlockReason($cat, $mode);
            if ($block !== null) {
                $skipped[$block] = ($skipped[$block] ?? 0) + 1;
                continue;
            }
            if (!empty($options['skip_empty'])
                && !self::childIds($id)
                && self::activeProductCountInScope($id, !empty($options['include_subcategories'])) === 0) {
                $skipped['Empty category (no products, no subcategories)'] =
                    ($skipped['Empty category (no products, no subcategories)'] ?? 0) + 1;
                continue;
            }
            $proposal = self::propose($id, $options);
            if ($proposal === null) {
                $skipped['No usable product image or manufacturer logo found'] =
                    ($skipped['No usable product image or manufacturer logo found'] ?? 0) + 1;
                continue;
            }
            if ($proposal['image'] === $cat['image']) {
                $skipped['Proposed image is already assigned'] =
                    ($skipped['Proposed image is already assigned'] ?? 0) + 1;
                continue;
            }
            $rows[] = [
                'categories_id' => $id,
                'name' => $cat['name'],
                'path' => self::categoryPath($id),
                'status' => $cat['status'],
                'current_image' => $cat['image'],
                'current_state' => $state,
                'proposed_image' => $proposal['image'],
                'source_type' => $proposal['source_type'],
                'source_id' => $proposal['source_id'],
                'source_name' => $proposal['source_name'],
                'reason' => $proposal['reason'],
                'shared_by' => self::imageCategoryUseCount($proposal['image']),
            ];
        }
        return ['rows' => $rows, 'skipped' => $skipped, 'considered' => $considered];
    }

    // ----------------------------------------------------------------- apply

    public static function newBatchId(): string
    {
        return date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
    }

    /**
     * Apply assignments. $items: list of
     * [categories_id, image, source_type, source_id].
     * Re-checks the mode against the live value for every row, logs the
     * previous value, clears stale bmz_cache thumbnails. Never touches
     * image files. Returns ['batch_id'=>, 'applied'=>n, 'results'=>[...]].
     */
    public static function applyBatch(array $items, string $mode, int $adminId, string $batchId = '', string $action = 'apply'): array
    {
        global $db;
        self::ensureTables();
        if ($batchId === '') {
            $batchId = self::newBatchId();
        }
        $results = [];
        $applied = 0;
        foreach ($items as $item) {
            $catId = (int)($item['categories_id'] ?? 0);
            $image = self::normalizeImage($item['image'] ?? '');
            $sourceType = (string)($item['source_type'] ?? 'product');
            $sourceId = (int)($item['source_id'] ?? 0);
            $row = ['categories_id' => $catId, 'image' => $image, 'status' => 'skipped', 'message' => ''];
            $r = $db->Execute("SELECT categories_image FROM " . TABLE_CATEGORIES
                . " WHERE categories_id = $catId");
            if ($r->EOF) {
                $row['message'] = 'Category no longer exists';
                $results[] = $row;
                continue;
            }
            $current = self::normalizeImage($r->fields['categories_image'] ?? '');
            $cat = ['id' => $catId, 'image' => $current, 'status' => 1, 'parent_id' => 0, 'name' => ''];
            if ($image !== '' && !self::imageFileExists($image)) {
                $row['message'] = 'Proposed image file does not exist; not assigned';
                $results[] = $row;
                continue;
            }
            if ($image === $current) {
                $row['message'] = 'Already assigned';
                $results[] = $row;
                continue;
            }
            // A manual pick / clear is an explicit per-category decision and
            // may replace an existing image; bulk modes are gated.
            if ($action === 'apply') {
                $block = self::modeBlockReason($cat, $mode);
                if ($block !== null) {
                    $row['message'] = $block;
                    $results[] = $row;
                    continue;
                }
            }
            $db->Execute("UPDATE " . TABLE_CATEGORIES . " SET categories_image = "
                . ($image === '' ? 'NULL' : "'" . zen_db_input($image) . "'")
                . ", last_modified = NOW() WHERE categories_id = $catId");
            $db->Execute("INSERT INTO " . self::logTable()
                . " (batch_id, categories_id, previous_image, new_image, source_type,"
                . " source_id, action, admin_id, date_added) VALUES ('"
                . zen_db_input($batchId) . "', $catId, "
                . ($current === '' ? 'NULL' : "'" . zen_db_input($current) . "'") . ", "
                . ($image === '' ? 'NULL' : "'" . zen_db_input($image) . "'") . ", '"
                . zen_db_input($sourceType) . "', $sourceId, '" . zen_db_input($action)
                . "', $adminId, NOW())");
            $cleared = self::clearBmzCache($current) + self::clearBmzCache($image);
            $applied++;
            $row['status'] = 'applied';
            $row['previous_image'] = $current;
            $row['message'] = 'Assigned' . ($cleared ? " ($cleared stale thumbnail(s) cleared)" : '');
            $results[] = $row;
        }
        // Category data changed; drop the per-request cache.
        self::$cats = null;
        self::$children = null;
        self::$imageUsers = null;
        return ['batch_id' => $batchId, 'applied' => $applied, 'results' => $results];
    }

    /**
     * Undo one batch: restore previous categories_image values.
     * A row is only restored when the category still holds the value this
     * batch set; anything changed since is left alone and reported.
     */
    public static function undoBatch(string $batchId, int $adminId): array
    {
        global $db;
        self::ensureTables();
        $results = [];
        $restored = 0;
        $r = $db->Execute("SELECT * FROM " . self::logTable() . " WHERE batch_id = '"
            . zen_db_input($batchId) . "' AND undone_at IS NULL ORDER BY log_id DESC");
        $rows = [];
        while (!$r->EOF) {
            $rows[] = $r->fields;
            $r->MoveNext();
        }
        foreach ($rows as $log) {
            $catId = (int)$log['categories_id'];
            $previous = self::normalizeImage($log['previous_image'] ?? '');
            $appliedImage = self::normalizeImage($log['new_image'] ?? '');
            $row = ['categories_id' => $catId, 'status' => 'skipped', 'message' => ''];
            $cur = $db->Execute("SELECT categories_image FROM " . TABLE_CATEGORIES
                . " WHERE categories_id = $catId");
            if ($cur->EOF) {
                $row['message'] = 'Category no longer exists';
                $results[] = $row;
                continue;
            }
            $current = self::normalizeImage($cur->fields['categories_image'] ?? '');
            if ($current !== $appliedImage) {
                $row['message'] = 'Changed since this batch ran; left as-is';
                $results[] = $row;
                continue;
            }
            $db->Execute("UPDATE " . TABLE_CATEGORIES . " SET categories_image = "
                . ($previous === '' ? 'NULL' : "'" . zen_db_input($previous) . "'")
                . ", last_modified = NOW() WHERE categories_id = $catId");
            $db->Execute("UPDATE " . self::logTable() . " SET undone_at = NOW(), undone_by = "
                . $adminId . " WHERE log_id = " . (int)$log['log_id']);
            self::clearBmzCache($current);
            self::clearBmzCache($previous);
            $restored++;
            $row['status'] = 'restored';
            $row['message'] = 'Restored previous image' . ($previous === '' ? ' (none)' : '');
            $results[] = $row;
        }
        self::$cats = null;
        self::$children = null;
        self::$imageUsers = null;
        return ['batch_id' => $batchId, 'restored' => $restored, 'results' => $results];
    }

    /** Most recent batch that still has un-undone rows, or ''. */
    public static function lastUndoableBatch(): string
    {
        global $db;
        self::ensureTables();
        $r = $db->Execute("SELECT batch_id FROM " . self::logTable()
            . " WHERE undone_at IS NULL ORDER BY log_id DESC LIMIT 1");
        return $r->EOF ? '' : (string)$r->fields['batch_id'];
    }

    /** Batch summaries, newest first. */
    public static function batches(int $limit = 25): array
    {
        global $db;
        self::ensureTables();
        $out = [];
        $r = $db->Execute("SELECT batch_id, MIN(date_added) AS started, COUNT(*) AS rows_total,"
            . " SUM(undone_at IS NOT NULL) AS rows_undone, MAX(action) AS action,"
            . " MAX(admin_id) AS admin_id FROM " . self::logTable()
            . " GROUP BY batch_id ORDER BY MAX(log_id) DESC LIMIT " . max(1, $limit));
        while (!$r->EOF) {
            $out[] = [
                'batch_id' => (string)$r->fields['batch_id'],
                'started' => (string)$r->fields['started'],
                'rows_total' => (int)$r->fields['rows_total'],
                'rows_undone' => (int)$r->fields['rows_undone'],
                'action' => (string)$r->fields['action'],
                'admin_id' => (int)$r->fields['admin_id'],
            ];
            $r->MoveNext();
        }
        return $out;
    }

    /** Log rows for one batch (or the most recent rows overall). */
    public static function logRows(string $batchId = '', int $limit = 100): array
    {
        global $db;
        self::ensureTables();
        $where = $batchId !== '' ? "WHERE batch_id = '" . zen_db_input($batchId) . "'" : '';
        $out = [];
        $r = $db->Execute("SELECT * FROM " . self::logTable() . " $where"
            . " ORDER BY log_id DESC LIMIT " . max(1, $limit));
        while (!$r->EOF) {
            $out[] = $r->fields;
            $r->MoveNext();
        }
        return $out;
    }
}
