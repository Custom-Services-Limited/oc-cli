<?php

namespace OpenCart\CLI\Support;

class ProductPayloadBuilder
{
    /**
     * Payload keys and the model getter suffix. Each OpenCart version offers its own subset.
     */
    private const RELATIONS = [
        'product_description' => 'Descriptions',
        'product_category' => 'Categories',
        'product_filter' => 'Filters',
        'product_attribute' => 'Attributes',
        'product_option' => 'Options',
        'product_image' => 'Images',
        'product_discount' => 'Discounts',
        'product_special' => 'Specials',
        'product_reward' => 'Rewards',
        'product_download' => 'Downloads',
        'product_store' => 'Stores',
        'product_seo_url' => 'SeoUrls',
        'product_layout' => 'Layouts',
        'product_related' => 'Related',
        'product_recurring' => 'Recurrings',
        'product_subscription' => 'Subscriptions',
        'product_code' => 'Codes',
    ];

    /**
     * @var OpenCartRuntime
     */
    private $runtime;

    /**
     * @var mixed
     */
    private $productModel;

    public function __construct(OpenCartRuntime $runtime)
    {
        $this->runtime = $runtime;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function buildCreatePayload(array $input): array
    {
        $registry = $this->runtime->registry();
        $config = $registry->get('config');
        $languageId = (int) $config->get('config_language_id');
        $name = (string) $input['name'];
        $description = (string) ($input['description'] ?? '');
        $metaTitle = (string) ($input['meta_title'] ?? $name);
        $sku = (string) ($input['sku'] ?: $input['model']);

        return [
            'model' => (string) $input['model'],
            'master_id' => 0,
            'variant' => [],
            'override' => [],
            'sku' => $sku,
            'product_code' => [['code' => 'SKU', 'value' => $sku]],
            'upc' => '',
            'ean' => '',
            'jan' => '',
            'isbn' => '',
            'mpn' => '',
            'location' => '',
            'quantity' => (int) ($input['quantity'] ?? 0),
            'minimum' => 1,
            'subtract' => (int) ($input['subtract'] ?? 1),
            'stock_status_id' => (int) ($config->get('config_stock_status_id') ?: 7),
            'date_available' => date('Y-m-d'),
            'manufacturer_id' => (int) ($input['manufacturer_id'] ?? 0),
            'shipping' => 1,
            'price' => (float) $input['price'],
            'points' => 0,
            'weight' => (float) ($input['weight'] ?? 0),
            'weight_class_id' => (int) ($config->get('config_weight_class_id') ?: 1),
            'length' => 0,
            'width' => 0,
            'height' => 0,
            'length_class_id' => (int) ($config->get('config_length_class_id') ?: 1),
            'status' => (int) $input['status'],
            'tax_class_id' => 0,
            'sort_order' => 0,
            'image' => (string) ($input['image'] ?? ''),
            'product_description' => [
                $languageId => [
                    'name' => $name,
                    'description' => $description,
                    'tag' => '',
                    'meta_title' => $metaTitle,
                    'meta_description' => '',
                    'meta_keyword' => '',
                ],
            ],
            'product_store' => [0],
            'product_attribute' => [],
            'product_option' => [],
            'product_recurring' => [],
            'product_subscription' => [],
            'keyword' => '',
            'product_discount' => [],
            'product_special' => [],
            'product_image' => [],
            'product_download' => [],
            'product_category' => $this->resolveCategoryIds($input['category'] ?? null),
            'product_filter' => [],
            'product_related' => [],
            'product_reward' => [],
            'product_seo_url' => [],
            'product_layout' => [],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadEditablePayload(int $productId): ?array
    {
        $model = $this->productModel();
        $product = $model->getProduct($productId);

        if (!$product) {
            return null;
        }

        $payload = $product;
        foreach (self::RELATIONS as $key => $suffix) {
            $method = ModelMethods::find($model, 'getProduct' . $suffix, 'get' . $suffix);
            if ($method !== null) {
                $payload[$key] = $model->{$method}($productId);
            }
        }

        // OpenCart 4.1 saves the value of text and date options only when they carry no list of choices.
        foreach ($payload['product_option'] ?? [] as $index => $option) {
            if (!in_array($option['type'], ['select', 'radio', 'checkbox', 'image'], true)) {
                unset($payload['product_option'][$index]['product_option_value']);
            }
        }

        // OpenCart 4.0 returns these as JSON but encodes them again when saving.
        foreach (['variant', 'override'] as $key) {
            if (isset($payload[$key]) && is_string($payload[$key])) {
                $payload[$key] = json_decode($payload[$key], true) ?: [];
            }
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $updates
     * @return array<string, mixed>
     */
    public function applyUpdates(array $payload, array $updates): array
    {
        $languageId = (int) $this->runtime->registry()->get('config')->get('config_language_id');
        if (!isset($payload['product_description'][$languageId])) {
            $payload['product_description'][$languageId] = [
                'name' => $payload['name'] ?? '',
                'description' => '',
                'tag' => '',
                'meta_title' => $payload['name'] ?? '',
                'meta_description' => '',
                'meta_keyword' => '',
            ];
        }

        if (array_key_exists('name', $updates) && $updates['name'] !== null) {
            $payload['product_description'][$languageId]['name'] = (string) $updates['name'];
        }

        if (array_key_exists('description', $updates) && $updates['description'] !== null) {
            $payload['product_description'][$languageId]['description'] = (string) $updates['description'];
        }

        if (array_key_exists('meta_title', $updates) && $updates['meta_title'] !== null) {
            $payload['product_description'][$languageId]['meta_title'] = (string) $updates['meta_title'];
        }

        if (array_key_exists('model', $updates) && $updates['model'] !== null) {
            $payload['model'] = (string) $updates['model'];
        }

        if (array_key_exists('sku', $updates) && $updates['sku'] !== null) {
            $payload['sku'] = (string) $updates['sku'];

            if (isset($payload['product_code'])) {
                $payload['product_code'] = array_filter($payload['product_code'], static function (array $code): bool {
                    return strcasecmp((string) $code['code'], 'SKU') !== 0;
                });
                $payload['product_code'][] = ['code' => 'SKU', 'value' => $payload['sku']];
            }
        }

        if (array_key_exists('price', $updates) && $updates['price'] !== null) {
            $payload['price'] = (float) $updates['price'];
        }

        if (array_key_exists('quantity', $updates) && $updates['quantity'] !== null) {
            $payload['quantity'] = (int) $updates['quantity'];
        }

        if (array_key_exists('status', $updates) && $updates['status'] !== null) {
            $payload['status'] = (int) $updates['status'];
        }

        if (array_key_exists('image', $updates) && $updates['image'] !== null) {
            $payload['image'] = (string) $updates['image'];
        }

        if (array_key_exists('subtract', $updates) && $updates['subtract'] !== null) {
            $payload['subtract'] = (int) $updates['subtract'];
        }

        if (array_key_exists('manufacturer_id', $updates) && $updates['manufacturer_id'] !== null) {
            $payload['manufacturer_id'] = (int) $updates['manufacturer_id'];
        }

        if (array_key_exists('category', $updates) && $updates['category'] !== null) {
            $payload['product_category'] = $this->resolveCategoryIds($updates['category']);
        }

        return empty($payload['master_id']) ? $payload : $this->markOverrides($payload, $updates, $languageId);
    }

    /**
     * An OpenCart 4 variant takes every value from its master product unless the value is marked as its own.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $updates
     * @return array<string, mixed>
     */
    private function markOverrides(array $payload, array $updates, int $languageId): array
    {
        foreach (array_keys($updates) as $field) {
            if ($updates[$field] === null || $field === 'quantity') {
                continue;
            }

            if (in_array($field, ['name', 'description', 'meta_title'], true)) {
                $payload['override']['product_description'][$languageId][$field] = '1';
            } elseif ($field === 'category') {
                $payload['override']['product_category'] = '1';
            } else {
                $key = $field === 'sku' && isset($payload['product_code']) ? 'product_code' : $field;
                $payload['override'][$key] = '1';
            }
        }

        return $payload;
    }

    /**
     * Save like the admin does, which on OpenCart 4 also passes master product changes on to the variants.
     *
     * @param array<string, mixed> $payload
     */
    public function save(int $productId, array $payload): void
    {
        $model = $this->productModel();
        $model->editProduct($productId, $payload);

        if (ModelMethods::find($model, 'editVariants') !== null) {
            $model->editVariants($productId, $payload);
        }
    }

    /**
     * Compare exactly. The model filter also matches prefixes, and product codes on OpenCart 4.1.
     */
    public function modelExists(string $model, int $excludeProductId = 0): bool
    {
        $db = $this->runtime->database();
        $query = $db->query(
            "SELECT model FROM `" . $this->runtime->getDatabasePrefix() . "product` "
            . "WHERE model = '" . $db->escape($model) . "' AND product_id <> '" . $excludeProductId . "'"
        );

        return in_array($model, array_column($query->rows, 'model'), true);
    }

    /**
     * @param mixed $value
     * @return int[]
     */
    public function resolveCategoryIds($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $db = $this->runtime->database();
        $prefix = $this->runtime->getDatabasePrefix();
        $languageId = (int) $this->runtime->registry()->get('config')->get('config_language_id');
        $values = is_array($value) ? $value : preg_split('/\s*,\s*/', (string) $value);
        $resolved = [];

        foreach ($values as $item) {
            if ($item === null || $item === '') {
                continue;
            }

            if (is_numeric($item)) {
                $query = $db->query(
                    "SELECT category_id FROM `" . $prefix . "category` WHERE category_id = '" . (int) $item . "'"
                );
            } else {
                $query = $db->query(
                    "SELECT category_id FROM `" . $prefix . "category_description` " .
                    "WHERE language_id = '" . $languageId . "' AND name = '" . $db->escape((string) $item) . "'"
                );
            }

            if (!empty($query->row['category_id'])) {
                $resolved[] = (int) $query->row['category_id'];
            }
        }

        return array_values(array_unique($resolved));
    }

    /**
     * @return mixed
     */
    public function productModel()
    {
        if ($this->productModel === null) {
            $this->productModel = $this->runtime->model('catalog/product');
        }

        return $this->productModel;
    }
}
