<?php

declare(strict_types=1);

namespace app\controllers;

use app\models\Product;
use app\services\ProductService;
use app\services\CacheService;
use yii\web\Controller;
use yii\web\Response;
use yii\filters\VerbFilter;
use yii\filters\AccessControl;
use yii\data\ActiveDataProvider;
use yii\web\NotFoundHttpException;
use yii\web\BadRequestHttpException;

/**
 * Advanced Product Controller demonstrating enterprise patterns
 * 
 * Features:
 * - Service layer integration
 * - Advanced caching strategies
 * - Proper error handling
 * - API-first design
 * - Performance optimization
 * 
 * @author Senior Developer
 * @since 1.0
 */
class ProductController extends Controller
{
    private ProductService $productService;
    private CacheService $cacheService;

    public function __construct(
        string $id,
        $module,
        ProductService $productService,
        CacheService $cacheService,
        array $config = []
    ) {
        $this->productService = $productService;
        $this->cacheService = $cacheService;
        parent::__construct($id, $module, $config);
    }

    /**
     * Configure controller behaviors
     */
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [
                    [
                        'allow' => true,
                        'actions' => ['index', 'view'],
                        'roles' => ['@', '?'],
                    ],
                    [
                        'allow' => true,
                        'actions' => ['create', 'update', 'delete', 'bulk-update'],
                        'roles' => ['admin', 'manager'],
                    ],
                ],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'delete' => ['POST', 'DELETE'],
                    'bulk-update' => ['POST', 'PUT'],
                ],
            ],
        ];
    }

    /**
     * Display paginated product list with advanced filtering
     * 
     * @return string|Response
     */
    public function actionIndex(): string|Response
    {
        $cacheKey = 'products_index_' . md5(serialize(\Yii::$app->request->queryParams));
        
        $dataProvider = $this->cacheService->getOrSet(
            $cacheKey,
            fn() => $this->productService->getFilteredProducts(\Yii::$app->request->queryParams),
            300 // 5 minutes cache
        );

        if (\Yii::$app->request->isAjax) {
            return $this->asJson([
                'success' => true,
                'data' => $dataProvider->getModels(),
                'pagination' => [
                    'totalCount' => $dataProvider->getTotalCount(),
                    'pageSize' => $dataProvider->pagination->pageSize,
                    'currentPage' => $dataProvider->pagination->page + 1,
                ],
            ]);
        }

        return $this->render('index', [
            'dataProvider' => $dataProvider,
        ]);
    }

    /**
     * Display single product with related data
     * 
     * @param int $id Product ID
     * @return string|Response
     * @throws NotFoundHttpException
     */
    public function actionView(int $id): string|Response
    {
        $product = $this->productService->getProductWithRelations($id);
        
        if (!$product) {
            throw new NotFoundHttpException('Product not found');
        }

        // Track product view for analytics
        $this->productService->trackProductView($product, \Yii::$app->user->id);

        if (\Yii::$app->request->isAjax) {
            return $this->asJson([
                'success' => true,
                'data' => $product->toArray([], ['category', 'reviews', 'variants']),
            ]);
        }

        return $this->render('view', [
            'model' => $product,
        ]);
    }

    /**
     * Create new product with validation and file upload
     * 
     * @return string|Response
     */
    public function actionCreate(): string|Response
    {
        try {
            $result = $this->productService->createProduct(
                \Yii::$app->request->post(),
                \Yii::$app->request->getBodyParams()
            );

            if (\Yii::$app->request->isAjax) {
                return $this->asJson([
                    'success' => true,
                    'message' => 'Product created successfully',
                    'data' => $result->toArray(),
                ]);
            }

            \Yii::$app->session->setFlash('success', 'Product created successfully');
            return $this->redirect(['view', 'id' => $result->id]);

        } catch (\Exception $e) {
            \Yii::error("Product creation failed: " . $e->getMessage());
            
            if (\Yii::$app->request->isAjax) {
                return $this->asJson([
                    'success' => false,
                    'message' => $e->getMessage(),
                ]);
            }

            \Yii::$app->session->setFlash('error', $e->getMessage());
            return $this->render('create');
        }
    }

    /**
     * Bulk update multiple products
     * 
     * @return Response
     * @throws BadRequestHttpException
     */
    public function actionBulkUpdate(): Response
    {
        $data = \Yii::$app->request->post();
        
        if (empty($data['ids']) || empty($data['updates'])) {
            throw new BadRequestHttpException('Invalid bulk update data');
        }

        try {
            $result = $this->productService->bulkUpdateProducts(
                $data['ids'],
                $data['updates']
            );

            return $this->asJson([
                'success' => true,
                'message' => "Updated {$result['updated']} products successfully",
                'data' => $result,
            ]);

        } catch (\Exception $e) {
            \Yii::error("Bulk update failed: " . $e->getMessage());
            
            return $this->asJson([
                'success' => false,
                'message' => $e->getMessage(),
            ]);
        }
    }
}