<?php
/**
 * Lets any kind of shop describe what it sells: a business type (beads and crafts, pharmacy,
 * hardware ...) that suggests units, product fields and starter categories; units the shop adds
 * itself (strand, yard, gross ...); its own product fields (bead size, material, expiry ...);
 * and the values those fields take on each product, which are also what variants are made from.
 *
 * Stored in settings key 'catalog' => ['units' => [...], 'fields' => [...]] and shops.business_type.
 */

declare(strict_types=1);

final class CatalogSetup
{
    /** Units every shop has. Shops add more in Settings → Products. */
    public const STANDARD_UNITS = ['pcs', 'kg', 'g', 'l', 'ml', 'carton', 'pack', 'box', 'bag', 'dozen', 'crate', 'bottle', 'tin',
        'sachet', 'roll', 'pair', 'set', 'm', 'cm', 'yard', 'ft'];

    public const FIELD_TYPES = ['text', 'number', 'select'];

    /** key => label, suggested extra units, suggested product fields, starter categories. */
    public const TYPES = [
        'general' => ['label' => 'General store / supermarket', 'units' => [], 'fields' => [],
            'categories' => ['General']],
        'grocery' => ['label' => 'Grocery / provisions', 'units' => ['bundle', 'olonka'],
            'fields' => [['key' => 'expiry_date', 'label' => 'Expiry date', 'type' => 'text', 'options' => [], 'on_receipt' => false]],
            'categories' => ['Beverages', 'Groceries', 'Toiletries', 'Household', 'Frozen']],
        'beads_crafts' => ['label' => 'Beads & crafts', 'units' => ['strand', 'string', 'gross', 'hank', 'bead'],
            'fields' => [
                ['key' => 'bead_type', 'label' => 'Bead type', 'type' => 'select', 'options' => ['Krobo', 'Glass', 'Seed', 'Brass', 'Wooden', 'Bauxite', 'Recycled glass', 'Plastic'], 'on_receipt' => true],
                ['key' => 'colour', 'label' => 'Colour', 'type' => 'select', 'options' => ['Red', 'Blue', 'Green', 'Yellow', 'Black', 'White', 'Gold', 'Multi'], 'on_receipt' => true],
                ['key' => 'bead_size', 'label' => 'Bead size', 'type' => 'select', 'options' => ['4mm', '6mm', '8mm', '10mm', '12mm'], 'on_receipt' => true],
                ['key' => 'length', 'label' => 'Strand length', 'type' => 'text', 'options' => [], 'on_receipt' => false],
            ],
            'categories' => ['Loose beads', 'Waist beads', 'Necklaces', 'Bracelets', 'Earrings', 'Supplies']],
        'fashion' => ['label' => 'Fashion, fabrics & shoes', 'units' => ['yard', 'piece'],
            'fields' => [
                ['key' => 'size', 'label' => 'Size', 'type' => 'select', 'options' => ['XS', 'S', 'M', 'L', 'XL', 'XXL'], 'on_receipt' => true],
                ['key' => 'colour', 'label' => 'Colour', 'type' => 'select', 'options' => ['Black', 'White', 'Red', 'Blue', 'Green', 'Brown', 'Print'], 'on_receipt' => true],
                ['key' => 'fabric', 'label' => 'Fabric', 'type' => 'text', 'options' => [], 'on_receipt' => false],
            ],
            'categories' => ['Clothing', 'Fabrics', 'Shoes', 'Bags', 'Accessories']],
        'pharmacy' => ['label' => 'Pharmacy / chemist', 'units' => ['strip', 'blister', 'vial', 'tube'],
            'fields' => [
                ['key' => 'strength', 'label' => 'Strength', 'type' => 'text', 'options' => [], 'on_receipt' => true],
                ['key' => 'batch_no', 'label' => 'Batch number', 'type' => 'text', 'options' => [], 'on_receipt' => false],
                ['key' => 'expiry_date', 'label' => 'Expiry date', 'type' => 'text', 'options' => [], 'on_receipt' => false],
            ],
            'categories' => ['Prescription', 'Over the counter', 'Vitamins', 'Baby care', 'First aid']],
        'hardware' => ['label' => 'Hardware & building', 'units' => ['length', 'sheet', 'bundle', 'gallon'],
            'fields' => [
                ['key' => 'size', 'label' => 'Size', 'type' => 'text', 'options' => [], 'on_receipt' => true],
                ['key' => 'gauge', 'label' => 'Gauge', 'type' => 'text', 'options' => [], 'on_receipt' => false],
            ],
            'categories' => ['Building materials', 'Plumbing', 'Electrical', 'Paint', 'Tools']],
        'electronics' => ['label' => 'Electronics & phones', 'units' => ['unit'],
            'fields' => [
                ['key' => 'brand', 'label' => 'Brand', 'type' => 'text', 'options' => [], 'on_receipt' => true],
                ['key' => 'model', 'label' => 'Model', 'type' => 'text', 'options' => [], 'on_receipt' => true],
                ['key' => 'warranty_months', 'label' => 'Warranty (months)', 'type' => 'number', 'options' => [], 'on_receipt' => true],
            ],
            'categories' => ['Phones', 'Accessories', 'Computers', 'Audio', 'Home appliances']],
        'agro' => ['label' => 'Agro supplies', 'units' => ['sack', 'gallon'],
            'fields' => [['key' => 'pack_size', 'label' => 'Pack size', 'type' => 'text', 'options' => [], 'on_receipt' => true]],
            'categories' => ['Seeds', 'Fertiliser', 'Agrochemicals', 'Tools', 'Animal feed']],
        'cosmetics' => ['label' => 'Cosmetics & beauty', 'units' => ['jar', 'tube'],
            'fields' => [
                ['key' => 'shade', 'label' => 'Shade', 'type' => 'text', 'options' => [], 'on_receipt' => true],
                ['key' => 'volume', 'label' => 'Size / volume', 'type' => 'text', 'options' => [], 'on_receipt' => false],
            ],
            'categories' => ['Hair', 'Skin care', 'Make-up', 'Fragrance']],
        'food' => ['label' => 'Restaurant / chop bar / bakery', 'units' => ['plate', 'portion', 'loaf'],
            'fields' => [], 'categories' => ['Meals', 'Drinks', 'Snacks', 'Bakery']],
        'other' => ['label' => 'Other', 'units' => [], 'fields' => [], 'categories' => ['General']],
    ];

    public static function typeKeys(): array
    {
        return array_keys(self::TYPES);
    }

    /** For the registration and settings pages. */
    public static function publicTypes(): array
    {
        $out = [];
        foreach (self::TYPES as $k => $t) {
            $out[] = ['key' => $k, 'label' => $t['label'], 'units' => $t['units'], 'fields' => $t['fields'], 'categories' => $t['categories']];
        }
        return $out;
    }

    public static function config(int $shopId): array
    {
        $c = Settings::get($shopId, 'catalog');
        return is_array($c) ? $c + ['units' => [], 'fields' => []] : ['units' => [], 'fields' => []];
    }

    /** Standard units plus the shop's own. */
    public static function units(int $shopId): array
    {
        return array_values(array_unique(array_merge(self::STANDARD_UNITS, self::config($shopId)['units'])));
    }

    public static function assertUnit(int $shopId, string $unit): void
    {
        if (!in_array($unit, self::units($shopId), true)) {
            throw ValidationException::field('unit', 'Pick a unit from the list, or add "' . $unit . '" in Settings → Products first.');
        }
    }

    /** Validates the 'catalog' setting. */
    public static function clean(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('Must be an object.');
        }
        $units = [];
        foreach ((array) ($value['units'] ?? []) as $u) {
            $u = strtolower(trim((string) $u));
            if ($u === '' || in_array($u, self::STANDARD_UNITS, true)) {
                continue;
            }
            if (!preg_match('/^[a-z][a-z0-9 .\/-]{0,15}$/', $u)) {
                throw new InvalidArgumentException("Unit \"$u\": letters, numbers, spaces, dot, slash or dash, up to 16 characters.");
            }
            $units[$u] = $u;
        }
        if (count($units) > 40) {
            throw new InvalidArgumentException('Up to 40 extra units.');
        }
        $fields = [];
        foreach ((array) ($value['fields'] ?? []) as $f) {
            if (!is_array($f)) {
                throw new InvalidArgumentException('Each product field must be an object.');
            }
            $label = trim((string) ($f['label'] ?? ''));
            if ($label === '' || mb_strlen($label) > 40) {
                throw new InvalidArgumentException('Each product field needs a name of up to 40 characters.');
            }
            $key = trim((string) ($f['key'] ?? '')) ?: $label;
            $key = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($key)), '_');
            if ($key === '' || strlen($key) > 32) {
                throw new InvalidArgumentException("Field \"$label\" needs a shorter name.");
            }
            if (isset($fields[$key])) {
                throw new InvalidArgumentException("Two product fields are both called \"$label\".");
            }
            $type = in_array($f['type'] ?? 'text', self::FIELD_TYPES, true) ? $f['type'] : 'text';
            $options = [];
            foreach ((array) ($f['options'] ?? []) as $o) {
                $o = trim((string) $o);
                if ($o !== '' && mb_strlen($o) <= 40) {
                    $options[$o] = $o;
                }
            }
            if ($type === 'select' && $options === []) {
                throw new InvalidArgumentException("Field \"$label\" is a list: give it at least one choice.");
            }
            if (count($options) > 50) {
                throw new InvalidArgumentException("Field \"$label\": up to 50 choices.");
            }
            $fields[$key] = ['key' => $key, 'label' => $label, 'type' => $type, 'options' => array_values($options), 'on_receipt' => !empty($f['on_receipt'])];
        }
        if (count($fields) > 15) {
            throw new InvalidArgumentException('Up to 15 product fields.');
        }
        return ['units' => array_values($units), 'fields' => array_values($fields)];
    }

    /**
     * Product field values in → only the shop's fields, typed and trimmed. Unknown keys are refused
     * so typos don't silently vanish. Returns null when nothing is set.
     */
    public static function cleanAttributes(int $shopId, ?array $in): ?array
    {
        if ($in === null) {
            return null;
        }
        $fields = [];
        foreach (self::config($shopId)['fields'] as $f) {
            $fields[$f['key']] = $f;
        }
        $out = [];
        foreach ($in as $k => $v) {
            if (!isset($fields[$k])) {
                throw ValidationException::field('attributes', "\"$k\" is not one of this shop's product fields.");
            }
            if ($v === null || (is_string($v) && trim($v) === '')) {
                continue;
            }
            $f = $fields[$k];
            if (is_array($v) || is_object($v)) {
                throw ValidationException::field('attributes', "{$f['label']}: one value only.");
            }
            $v = trim((string) $v);
            if ($f['type'] === 'number' && !is_numeric($v)) {
                throw ValidationException::field('attributes', "{$f['label']} must be a number.");
            }
            if ($f['type'] === 'select' && !in_array($v, $f['options'], true)) {
                throw ValidationException::field('attributes', "{$f['label']}: pick one of " . implode(', ', $f['options']) . '.');
            }
            if (mb_strlen($v) > 120) {
                throw ValidationException::field('attributes', "{$f['label']}: up to 120 characters.");
            }
            $out[$k] = $f['type'] === 'number' ? $v + 0 : $v;
        }
        return $out === [] ? null : $out;
    }

    /**
     * Applies a business type: records it on the shop, adds its suggested units and fields to the
     * shop's own (keeping anything already there) and creates any of its starter categories that
     * are missing. Safe to run again.
     */
    public static function applyType(int $shopId, string $type, ?int $userId = null): array
    {
        if (!isset(self::TYPES[$type])) {
            throw ValidationException::field('business_type', 'Pick a business type from the list.');
        }
        $preset = self::TYPES[$type];
        DB::exec('UPDATE shops SET business_type = :t, row_version = row_version + 1 WHERE id = :s', ['t' => $type, 's' => $shopId]);
        $cur = self::config($shopId);
        $have = array_column($cur['fields'], 'key');
        $fields = $cur['fields'];
        foreach ($preset['fields'] as $f) {
            if (!in_array($f['key'], $have, true)) {
                $fields[] = $f;
            }
        }
        $clean = self::clean(['units' => array_merge($cur['units'], $preset['units']), 'fields' => $fields]);
        Settings::set($shopId, 'catalog', $clean, $userId);
        $sort = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) FROM categories WHERE shop_id = :s', ['s' => $shopId]);
        foreach ($preset['categories'] as $name) {
            $exists = DB::value('SELECT id FROM categories WHERE shop_id = :s AND name = :n AND deleted_at IS NULL', ['s' => $shopId, 'n' => $name]);
            if ($exists === null) {
                DB::insert('categories', ['shop_id' => $shopId, 'name' => $name, 'sort_order' => ++$sort]);
            }
        }
        return $clean;
    }

    /** "Red / 6mm" from the variant's chosen values, in field order. */
    public static function variantLabel(array $choice): string
    {
        return implode(' / ', array_map('strval', array_values($choice)));
    }
}
