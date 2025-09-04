<?php

declare(strict_types=1);

namespace app\models;

use yii\db\ActiveRecord;
use yii\behaviors\TimestampBehavior;
use yii\behaviors\BlameableBehavior;
use yii\behaviors\SluggableBehavior;
use yii\web\UploadedFile;

/**
 * Advanced Product Model with enterprise features
 * 
 * Features:
 * - Automatic behaviors (timestamp, blameable, sluggable)
 * - Advanced validation rules
 * - Relationship definitions
 * - Scopes and query methods
 * - Event handling
 * - JSON field handling
 * 
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $description
 * @property string $short_description
 * @property string $sku
 * @property float $price
 * @property float $compare_price
 * @property int $stock_quantity
 * @property string $status
 * @property array $images
 * @property array $attributes
 * @property array $seo_data
 * @property int $category_id
 * @property int $created_by
 * @property int $updated_by
 * @property int $created_at
 * @property int $updated_at
 * 
 * @author Senior Developer
 * @since 1.0
 */
class Product extends ActiveRecord
{
    // Status constants
    public const STATUS_DRAFT = 'draft';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_INACTIVE = 'inactive';
    public const STATUS_ARCHIVED = 'archived';

    // Stock status constants
    public const STOCK_IN_STOCK = 'in_stock';
    public const STOCK_LOW_STOCK = 'low_stock';
    public const STOCK_OUT_OF_STOCK = 'out_of_stock';

    /**
     * @var UploadedFile[]
     */
    public $imageFiles;

    /**
     * @var array Cached relationships
     */
    private array $_relationCache = [];

    /**
     * {@inheritdoc}
     */
    public static function tableName(): string
    {
        return '{{%products}}';
    }

    /**
     * {@inheritdoc}
     */
    public function behaviors(): array
    {
        return [
            'timestamp' => [
                'class' => TimestampBehavior::class,
            ],
            'blameable' => [
                'class' => BlameableBehavior::class,
                'createdByAttribute' => 'created_by',
                'updatedByAttribute' => 'updated_by',
            ],
            'sluggable' => [
                'class' => SluggableBehavior::class,
                'attribute' => 'name',
                'slugAttribute' => 'slug',
                'immutable' => true,
                'ensureUnique' => true,
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function rules(): array
    {
        return [
            // Required fields
            [['name', 'sku', 'price'], 'required'],
            
            // String fields with length validation
            [['name'], 'string', 'max' => 255],
            [['slug'], 'string', 'max' => 255],
            [['sku'], 'string', 'max' => 100],
            [['short_description'], 'string', 'max' => 500],
            [['description'], 'string'],
            
            // Numeric fields
            [['price', 'compare_price'], 'number', 'min' => 0],
            [['stock_quantity'], 'integer', 'min' => 0],
            [['category_id', 'created_by', 'updated_by'], 'integer'],
            
            // Status validation
            [['status'], 'in', 'range' => [
                self::STATUS_DRAFT,
                self::STATUS_ACTIVE,
                self::STATUS_INACTIVE,
                self::STATUS_ARCHIVED,
            ]],
            
            // JSON fields
            [['images', 'attributes', 'seo_data'], 'safe'],
            
            // Unique constraints
            [['sku'], 'unique'],
            [['slug'], 'unique'],
            
            // File upload
            [['imageFiles'], 'file', 'skipOnEmpty' => true, 'extensions' => 'png, jpg, jpeg, webp', 'maxFiles' => 10],
            
            // Custom validation
            [['price'], 'validatePrice'],
            [['sku'], 'validateSku'],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels(): array
    {
        return [
            'id' => 'ID',
            'name' => 'Product Name',
            'slug' => 'URL Slug',
            'description' => 'Description',
            'short_description' => 'Short Description',
            'sku' => 'SKU',
            'price' => 'Price',
            'compare_price' => 'Compare Price',
            'stock_quantity' => 'Stock Quantity',
            'status' => 'Status',
            'category_id' => 'Category',
            'created_at' => 'Created At',
            'updated_at' => 'Updated At',
        ];
    }

    /**
     * Get category relation
     */
    public function getCategory()
    {
        return $this->hasOne(Category::class, ['id' => 'category_id']);
    }

    /**
     * Get variants relation
     */
    public function getVariants()
    {
        return $this->hasMany(ProductVariant::class, ['product_id' => 'id']);
    }

    /**
     * Get reviews relation
     */
    public function getReviews()
    {
        return $this->hasMany(ProductReview::class, ['product_id' => 'id']);
    }

    /**
     * Get tags relation
     */
    public function getTags()
    {
        return $this->hasMany(Tag::class, ['id' => 'tag_id'])
            ->viaTable('{{%product_tags}}', ['product_id' => 'id']);
    }

    /**
     * Get creator relation
     */
    public function getCreatedBy()
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }

    /**
     * Scope: Active products only
     */
    public static function active()
    {
        return static::find()->where(['status' => self::STATUS_ACTIVE]);
    }

    /**
     * Scope: In stock products
     */
    public static function inStock()
    {
        return static::find()->where(['>', 'stock_quantity', 0]);
    }

    /**
     * Scope: By category
     */
    public static function byCategory(int $categoryId)
    {
        return static::find()->where(['category_id' => $categoryId]);
    }

    /**
     * Get stock status
     */
    public function getStockStatus(): string
    {
        if ($this->stock_quantity <= 0) {
            return self::STOCK_OUT_OF_STOCK;
        }
        
        if ($this->stock_quantity <= 10) {
            return self::STOCK_LOW_STOCK;
        }
        
        return self::STOCK_IN_STOCK;
    }

    /**
     * Get discount percentage
     */
    public function getDiscountPercentage(): float
    {
        if (!$this->compare_price || $this->compare_price <= $this->price) {
            return 0.0;
        }
        
        return round((($this->compare_price - $this->price) / $this->compare_price) * 100, 2);
    }

    /**
     * Get primary image URL
     */
    public function getPrimaryImageUrl(): ?string
    {
        $images = $this->images ?? [];
        return !empty($images) ? $images[0]['url'] ?? null : null;
    }

    /**
     * Get SEO title
     */
    public function getSeoTitle(): string
    {
        return $this->seo_data['title'] ?? $this->name;
    }

    /**
     * Get SEO description
     */
    public function getSeoDescription(): string
    {
        return $this->seo_data['description'] ?? $this->short_description ?? '';
    }

    /**
     * Custom price validation
     */
    public function validatePrice($attribute, $params): void
    {
        if ($this->compare_price && $this->price >= $this->compare_price) {
            $this->addError($attribute, 'Price must be less than compare price.');
        }
    }

    /**
     * Custom SKU validation
     */
    public function validateSku($attribute, $params): void
    {
        if (!preg_match('/^[A-Z0-9\-_]+$/', $this->sku)) {
            $this->addError($attribute, 'SKU must contain only uppercase letters, numbers, hyphens, and underscores.');
        }
    }

    /**
     * {@inheritdoc}
     */
    public function beforeSave($insert): bool
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }

        // Ensure JSON fields are properly formatted
        $this->images = $this->images ?? [];
        $this->attributes = $this->attributes ?? [];
        $this->seo_data = $this->seo_data ?? [];

        // Auto-generate short description if not provided
        if (empty($this->short_description) && !empty($this->description)) {
            $this->short_description = substr(strip_tags($this->description), 0, 200) . '...';
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function afterSave($insert, $changedAttributes): void
    {
        parent::afterSave($insert, $changedAttributes);

        // Clear cache
        \Yii::$app->cache->delete("product_{$this->id}");
        \Yii::$app->cache->deleteByTag('products');

        // Trigger events
        if ($insert) {
            $this->trigger('productCreated');
        } else {
            $this->trigger('productUpdated', new \yii\base\Event([
                'data' => $changedAttributes,
            ]));
        }
    }

    /**
     * {@inheritdoc}
     */
    public function toArray(array $fields = [], array $expand = [], $recursive = true): array
    {
        $data = parent::toArray($fields, $expand, $recursive);
        
        // Add computed fields
        $data['stock_status'] = $this->getStockStatus();
        $data['discount_percentage'] = $this->getDiscountPercentage();
        $data['primary_image_url'] = $this->getPrimaryImageUrl();
        $data['seo_title'] = $this->getSeoTitle();
        $data['seo_description'] = $this->getSeoDescription();
        
        return $data;
    }
}