<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Order;
use App\Service\OrderService;
use App\Service\PaymentService;
use App\Repository\OrderRepository;
use App\DTO\CreateOrderRequest;
use App\DTO\UpdateOrderRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Psr\Log\LoggerInterface;
use OpenApi\Attributes as OA;

/**
 * Advanced Order Management Controller
 * 
 * Implements enterprise-grade order processing with:
 * - Domain-driven design patterns
 * - Comprehensive validation
 * - Event-driven architecture
 * - Advanced error handling
 * - API documentation
 * - Security controls
 * 
 * @author Senior Developer
 * @since 1.0
 */
#[Route('/api/orders', name: 'api_order_')]
#[OA\Tag(name: 'Orders')]
class OrderController extends AbstractController
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly PaymentService $paymentService,
        private readonly OrderRepository $orderRepository,
        private readonly SerializerInterface $serializer,
        private readonly ValidatorInterface $validator,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * Get paginated orders with advanced filtering
     */
    #[Route('', name: 'index', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Get(
        path: '/api/orders',
        summary: 'Get orders with filtering and pagination',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', default: 20)),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'customer_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'date_from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'date_to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
        ]
    )]
    public function index(Request $request): JsonResponse
    {
        try {
            $filters = [
                'status' => $request->query->get('status'),
                'customer_id' => $request->query->getInt('customer_id'),
                'date_from' => $request->query->get('date_from'),
                'date_to' => $request->query->get('date_to'),
                'search' => $request->query->get('search'),
            ];

            $pagination = [
                'page' => max(1, $request->query->getInt('page', 1)),
                'limit' => min(100, max(1, $request->query->getInt('limit', 20))),
            ];

            // Apply user-specific filters for non-admin users
            if (!$this->isGranted('ROLE_ADMIN')) {
                $filters['customer_id'] = $this->getUser()->getId();
            }

            $result = $this->orderService->getFilteredOrders($filters, $pagination);

            return $this->json([
                'success' => true,
                'data' => $result['orders'],
                'pagination' => [
                    'current_page' => $pagination['page'],
                    'per_page' => $pagination['limit'],
                    'total' => $result['total'],
                    'total_pages' => (int) ceil($result['total'] / $pagination['limit']),
                ],
                'filters_applied' => array_filter($filters),
            ], Response::HTTP_OK, [], ['groups' => ['order:read']]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to fetch orders', [
                'error' => $e->getMessage(),
                'user_id' => $this->getUser()?->getId(),
                'filters' => $filters ?? [],
            ]);

            return $this->json([
                'success' => false,
                'message' => 'Failed to fetch orders',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get single order with detailed information
     */
    #[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '\d+'])]
    #[IsGranted('ORDER_VIEW', subject: 'order')]
    #[OA\Get(
        path: '/api/orders/{id}',
        summary: 'Get order details',
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))
        ]
    )]
    public function show(Order $order): JsonResponse
    {
        try {
            $orderData = $this->orderService->getOrderWithDetails($order);

            return $this->json([
                'success' => true,
                'data' => $orderData,
            ], Response::HTTP_OK, [], ['groups' => ['order:read', 'order:details']]);

        } catch (\Exception $e) {
            $this->logger->error('Failed to fetch order details', [
                'error' => $e->getMessage(),
                'order_id' => $order->getId(),
                'user_id' => $this->getUser()?->getId(),
            ]);

            return $this->json([
                'success' => false,
                'message' => 'Failed to fetch order details',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Create new order with validation and payment processing
     */
    #[Route('', name: 'create', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    #[OA\Post(
        path: '/api/orders',
        summary: 'Create new order',
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/CreateOrderRequest')
        )
    )]
    public function create(Request $request): JsonResponse
    {
        try {
            // Deserialize and validate request
            $createOrderRequest = $this->serializer->deserialize(
                $request->getContent(),
                CreateOrderRequest::class,
                'json'
            );

            $violations = $this->validator->validate($createOrderRequest);
            if (count($violations) > 0) {
                return $this->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $this->formatValidationErrors($violations),
                ], Response::HTTP_BAD_REQUEST);
            }

            // Create order through service layer
            $order = $this->orderService->createOrder(
                $createOrderRequest,
                $this->getUser()
            );

            // Process payment if payment method provided
            if ($createOrderRequest->paymentMethod) {
                $paymentResult = $this->paymentService->processPayment(
                    $order,
                    $createOrderRequest->paymentMethod
                );

                if (!$paymentResult->isSuccessful()) {
                    return $this->json([
                        'success' => false,
                        'message' => 'Payment processing failed',
                        'payment_error' => $paymentResult->getErrorMessage(),
                    ], Response::HTTP_PAYMENT_REQUIRED);
                }
            }

            $this->logger->info('Order created successfully', [
                'order_id' => $order->getId(),
                'user_id' => $this->getUser()->getId(),
                'total_amount' => $order->getTotalAmount(),
            ]);

            return $this->json([
                'success' => true,
                'message' => 'Order created successfully',
                'data' => $order,
            ], Response::HTTP_CREATED, [], ['groups' => ['order:read']]);

        } catch (\InvalidArgumentException $e) {
            return $this->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_BAD_REQUEST);

        } catch (\Exception $e) {
            $this->logger->error('Failed to create order', [
                'error' => $e->getMessage(),
                'user_id' => $this->getUser()?->getId(),
                'request_data' => $request->getContent(),
            ]);

            return $this->json([
                'success' => false,
                'message' => 'Failed to create order',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Update order status and details
     */
    #[Route('/{id}', name: 'update', methods: ['PUT', 'PATCH'], requirements: ['id' => '\d+'])]
    #[IsGranted('ORDER_EDIT', subject: 'order')]
    #[OA\Put(
        path: '/api/orders/{id}',
        summary: 'Update order',
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateOrderRequest')
        )
    )]
    public function update(Order $order, Request $request): JsonResponse
    {
        try {
            $updateOrderRequest = $this->serializer->deserialize(
                $request->getContent(),
                UpdateOrderRequest::class,
                'json'
            );

            $violations = $this->validator->validate($updateOrderRequest);
            if (count($violations) > 0) {
                return $this->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $this->formatValidationErrors($violations),
                ], Response::HTTP_BAD_REQUEST);
            }

            $updatedOrder = $this->orderService->updateOrder($order, $updateOrderRequest);

            $this->logger->info('Order updated successfully', [
                'order_id' => $order->getId(),
                'user_id' => $this->getUser()->getId(),
                'changes' => $updateOrderRequest->getChangedFields(),
            ]);

            return $this->json([
                'success' => true,
                'message' => 'Order updated successfully',
                'data' => $updatedOrder,
            ], Response::HTTP_OK, [], ['groups' => ['order:read']]);

        } catch (\InvalidArgumentException $e) {
            return $this->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_BAD_REQUEST);

        } catch (\Exception $e) {
            $this->logger->error('Failed to update order', [
                'error' => $e->getMessage(),
                'order_id' => $order->getId(),
                'user_id' => $this->getUser()?->getId(),
            ]);

            return $this->json([
                'success' => false,
                'message' => 'Failed to update order',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Cancel order with reason tracking
     */
    #[Route('/{id}/cancel', name: 'cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ORDER_CANCEL', subject: 'order')]
    #[OA\Post(
        path: '/api/orders/{id}/cancel',
        summary: 'Cancel order',
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))
        ]
    )]
    public function cancel(Order $order, Request $request): JsonResponse
    {
        try {
            $reason = $request->request->get('reason', 'Customer request');
            
            $cancelledOrder = $this->orderService->cancelOrder($order, $reason);

            $this->logger->info('Order cancelled', [
                'order_id' => $order->getId(),
                'user_id' => $this->getUser()->getId(),
                'reason' => $reason,
            ]);

            return $this->json([
                'success' => true,
                'message' => 'Order cancelled successfully',
                'data' => $cancelledOrder,
            ], Response::HTTP_OK, [], ['groups' => ['order:read']]);

        } catch (\InvalidArgumentException $e) {
            return $this->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], Response::HTTP_BAD_REQUEST);

        } catch (\Exception $e) {
            $this->logger->error('Failed to cancel order', [
                'error' => $e->getMessage(),
                'order_id' => $order->getId(),
                'user_id' => $this->getUser()?->getId(),
            ]);

            return $this->json([
                'success' => false,
                'message' => 'Failed to cancel order',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Format validation errors for API response
     */
    private function formatValidationErrors($violations): array
    {
        $errors = [];
        foreach ($violations as $violation) {
            $errors[$violation->getPropertyPath()] = $violation->getMessage();
        }
        return $errors;
    }
}