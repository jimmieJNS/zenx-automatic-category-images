# zenX Automatic Category Images

Category image audit and automatic assignment for Zen Cart 2.0.0 through 2.2.3.
Encapsulated plugin, no core edits. Original zenX code.

## What it does

- **Audit** (Catalog > zenX Automatic Category Images) — stats cards plus a
  filterable list (missing image / broken image file / shared image / OK /
  all, parent category, search) showing the current image, how many
  categories share it, direct product and subcategory counts, and what the
  module *would* assign under your saved settings. Auditing changes nothing.
- **Preview & Apply** — dry-run first, always. Options per run: apply mode
  (fill missing only / fill missing + fix broken files / overwrite existing
  images), prefer best product image or manufacturer logo, include
  subcategories, logo/product fallback, skip empty categories, active only,
  parent category, search, max rows, batch size. The preview lists every
  proposed assignment with current vs proposed thumbnails and the reason,
  plus counts of everything skipped and why. Untick anything, then apply —
  it runs in batches with a progress bar and a results summary.
- **Best product image** — candidates must exist on disk and must not be
  placeholder ("no picture available") images. Scoring prefers direct
  products over subcategory products, larger landscape images that crop
  cleanly into category tiles, and images many products in the category
  share; logo/icon/swatch filenames are penalised.
- **Manufacturer logo fallback** — the logo of the manufacturer with the
  most active products in the category (subcategories optional), used when
  preferred or when no usable product image exists.
- **Manual Pick** — per category, choose from the actual product images and
  manufacturer logos present in that category (subcategories optional), or
  clear the category image. A manual pick replaces the current image.
- **History & Undo** — every apply (bulk or manual) is logged as a batch
  with the previous `categories_image` value. Undo the last batch or any
  batch; rows changed since the batch ran are left alone and reported.
- **Settings** — enabled, default mode, include subcategories, prefer
  product/logo, fallback, skip empty, active only, batch size, and the
  placeholder filename patterns (also under Configuration > zenX Automatic
  Category Images).

## Safety rules (always on)

- Image **files** are never created, modified, moved or deleted. Assigning
  a category an existing product/logo image only changes the
  `categories_image` column, so filenames shared by many categories stay
  safe.
- Existing category images are never replaced unless you explicitly choose
  **overwrite** mode or make a manual pick. Broken-file replacement only
  happens in "fill missing + fix broken" or overwrite mode.
- Nothing is applied from the audit or preview screens until you tick rows
  and press Apply. Every apply re-checks the mode against the live value.
- Stale Image Handler (`bmz_cache`) thumbnails for the old and new image
  are cleared after a change (and after undo), so tiles update immediately.

## Install

Upload the `ZenxAutomaticCategoryImages` folder to `zc_plugins/`, then
install and enable it in Admin > Modules > Plugin Manager. The admin page
appears under Catalog > zenX Automatic Category Images.

## Notes

- Uninstall removes settings and the admin page but keeps the audit-log
  table (your undo history). To purge it manually:
  `DROP TABLE zenx_auto_cat_image_log;` (with your DB prefix).
- Category images assigned by this module point at existing product or
  manufacturer image paths. If that product image is later deleted from
  disk, the Audit tab will flag the category as a broken file.

GPL-2.0. Original zenX code.

## v1.0.3 (2026-12-21)

admin layout cleanup — sticky apply bar with unsaved-tick warning on Preview and Apply. Layout only — no settings, data or behavior changes.

## v1.0.4 (2026-12-23)

Zen Cart 2.0.0-2.2.3 compatibility: installer configuration key/group writes wrapped for 2.0.0 (no ScriptedInstallHelpers) and 2.0.1 (string-title addConfigurationGroup signature).


## v1.0.5 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
