<?php

declare(strict_types=1);

namespace app\services;

use app\models\Product;
use app\models\ProductAnalytics;
use app\repositories\ProductRepository;
use yii\data\ActiveDataProvider;
use yii\db\Transaction;
use yii\web\UploadedFile;

/**
 * Product Service Layer
 * 
 * Implements business logic for product management with:
 * - Repository pattern integration
 * - Transaction management
 * - Event dispatching
 * - File handling
 * - Analytics tracking
 * 
 * @author Senior Developer
 * @since 1.0
 */
class ProductService
{
    private ProductRepository $repository;
    private FileUploadService $fileService;
    private EventDispatcher $eventDispatcher;
    private CacheService $cacheService;

    public function __construct(
        ProductRepository $repository,
        FileUploadService $fileService,
        EventDispatcher $eventDispatcher,
        CacheService $cacheService
    ) {
        $this->repository = $repository;
        $this->fileService = $fileService;
        $this->eventDispatcher = $eventDispatcher;
        $this->cacheService = $cacheService;
    }

    /**
     * Get filtered products with advanced search and pagination
     * 
     * @param array $params Filter parameters
     * @return ActiveDataProvider
     */
    public function getFilteredProducts(array $params): ActiveDataProvider
    {
        $query = $this->repository->createFilteredQuery($params);
        
        // Apply advanced filters
        if (!empty($params['category_id'])) {
            $query->andWhere(['category_id' => $params['category_id']]);
        }

        if (!empty($params['price_range'])) {
            [$min, $max] = explode('-', $params['price_range']);
            $query->andWhere(['between', 'price', (float)$min, (float)$max]);
        }

        if (!empty($params['search'])) {
            $query->andWhere([
                'or',
                ['like', 'name', $params['search']],
                ['like', 'description', $params['search']],
                ['like', 'sku', $params['search']],
            ]);
        }

        // Apply sorting
        $sort = $params['sort'] ?? 'created_at';
        $order = $params['order'] ?? 'desc';
        $query->orderBy([$sort => $order === 'desc' ? SORT_DESC : SORT_ASC]);

        return new ActiveDataProvider([
            'query' => $query,
            'pagination' => [
                'pageSize' => $params['per_page'] ?? 20,
                'validatePage' => false,
            ],
        ]);
    }

    /**
     * Get product with all related data
     * 
     * @param int $id Product ID
     * @return Product|null
     */
    public function getProductWithRelations(int $id): ?Product
    {
        $cacheKey = "product_full_{$id}";
        
        return $this->cacheService->getOrSet(
            $cacheKey,
            fn() => $this->repository->findWithRelations($id, [
                'category',
                'variants',
                'reviews' => function ($query) {
                    $query->where(['status' => 'approved'])->limit(10);
                },
                'images',
                'tags',
            ]),
            600 // 10 minutes cache
        );
    }

    /**
     * Create new product with file uploads and validation
     * 
     * @param array $data Product data
     * @param array $files Uploaded files
     * @return Product
     * @throws \Exception
     */
    public function createProduct(array $data, array $files = []): Product
    {
        $transaction = \Yii::$app->db->beginTransaction();
        
        try {
            // Create product model
            $product = new Product();
            $product->load($data, '');
            
            // Handle file uploads
            if (!empty($files['images'])) {
                $uploadedImages = $this->fileService->uploadMultiple(
                    $files['images'],
                    'products',
                    ['jpg', 'jpeg', 'png', 'webp']
                );
                $product->images = $uploadedImages;
            }

            // Generate SEO-friendly slug
            $product->slug = $this->generateUniqueSlug($product->name);
            
            // Set default values
            $product->status = $product->status ?? Product::STATUS_DRAFT;
            $product->created_by = \Yii::$app->user->id;
            
            if (!$product->save()) {
                throw new \Exception('Failed to save product: ' . implode(', ', $product->getFirstErrors()));
            }

            // Handle product variants
            if (!empty($data['variants'])) {
                $this->createProductVariants($product, $data['variants']);
            }

            // Handle tags
            if (!empty($data['tags'])) {
                $this->attachTags($product, $data['tags']);
            }

            $transaction->commit();

            // Dispatch events
            $this->eventDispatcher->dispatch('product.created', [
                'product' => $product,
                'user_id' => \Yii::$app->user->id,
            ]);

            // Clear related caches
            $this->cacheService->deleteByTag('products');

            return $product;

        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Bulk update multiple products
     * 
     * @param array $ids Product IDs
     * @param array $updates Update data
     * @return array Update results
     */
    public function bulkUpdateProducts(array $ids, array $updates): array
    {
        $transaction = \Yii::$app->db->beginTransaction();
        
        try {
            $updated = 0;
            $errors = [];

            foreach ($ids as $id) {
                $product = $this->repository->findById((int)$id);
                
                if (!$product) {
                    $errors[] = "Product {$id} not found";
                    continue;
                }

                // Apply updates
                foreach ($updates as $field => $value) {
                    if ($product->hasAttribute($field)) {
                        $product->$field = $value;
                    }
                }

                $product->updated_by = \Yii::$app->user->id;
                
                if ($product->save()) {
                    $updated++;
                } else {
                    $errors[] = "Failed to update product {$id}: " . implode(', ', $product->getFirstErrors());
                }
            }

            $transaction->commit();

            // Clear caches
            $this->cacheService->deleteByTag('products');

            return [
                'updated' => $updated,
                'errors' => $errors,
                'total' => count($ids),
            ];

        } catch (\Exception $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Track product view for analytics
     * 
     * @param Product $product
     * @param int|null $userId
     */
    public function trackProductView(Product $product, ?int $userId = null): void
    {
        // Async analytics tracking
        \Yii::$app->queue->push(new \app\jobs\TrackProductViewJob([
            'product_id' => $product->id,
            'user_id' => $userId,
            'ip_address' => \Yii::$app->request->userIP,
            'user_agent' => \Yii::$app->request->userAgent,
            'timestamp' => time(),
        ]));

        // Update view counter (cached)
        $cacheKey = "product_views_{$product->id}";
        $views = $this->cacheService->get($cacheKey, 0);
        $this->cacheService->set($cacheKey, $views + 1, 3600);
    }

    /**
     * Generate unique slug for product
     * 
     * @param string $name Product name
     * @return string
     */
    private function generateUniqueSlug(string $name): string
    {
        $slug = \yii\helpers\Inflector::slug($name);
        $originalSlug = $slug;
        $counter = 1;

        while ($this->repository->existsBySlug($slug)) {
            $slug = $originalSlug . '-' . $counter++;
        }

        return $slug;
    }

    /**
     * Create product variants
     * 
     * @param Product $product
     * @param array $variants
     */
    private function createProductVariants(Product $product, array $variants): void
    {
        foreach ($variants as $variantData) {
            $variant = new \app\models\ProductVariant();
            $variant->product_id = $product->id;
            $variant->load($variantData, '');
            $variant->save();
        }
    }

    /**
     * Attach tags to product
     * 
     * @param Product $product
     * @param array $tags
     */
    private function attachTags(Product $product, array $tags): void
    {
        foreach ($tags as $tagName) {
            $tag = \app\models\Tag::findOrCreate($tagName);
            $product->link('tags', $tag);
        }
    }
}