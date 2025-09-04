<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Order;
use App\Entity\OrderItem;
use App\Entity\User;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use App\DTO\CreateOrderRequest;
use App\DTO\UpdateOrderRequest;
use App\Event\OrderCreatedEvent;
use App\Event\OrderUpdatedEvent;
use App\Event\OrderCancelledEvent;
use App\Exception\InsufficientStockException;
use App\Exception\InvalidOrderStateException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Security;
use Psr\Log\LoggerInterface;

/**
 * Order Service - Business Logic Layer
 * 
 * Implements complex order management with:
 * - Domain-driven design principles
 * - Event-driven architecture
 * - Transaction management
 * - Stock validation
 * - Price calculations
 * - State management
 * 
 * @author Senior Developer
 * @since 1.0
 */
class OrderService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly OrderRepository $orderRepository,
        private readonly ProductRepository $productRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly InventoryService $inventoryService,
        private readonly PricingService $pricingService,
        private readonly TaxService $taxService,
        private readonly ShippingService $shippingService,
        private readonly LoggerInterface $logger
    ) {}

    /**
     * Get filtered orders with pagination
     * 
     * @param array $filters Filter criteria
     * @param array $pagination Pagination settings
     * @return array Orders and total count
     */
    public function getFilteredOrders(array $filters, array $pagination): array
    {
        $queryBuilder = $this->orderRepository->createFilteredQueryBuilder($filters);
        
        // Apply pagination
        $offset = ($pagination['page'] - 1) * $pagination['limit'];
        $queryBuilder
            ->setFirstResult($offset)
            ->setMaxResults($pagination['limit']);

        // Get total count for pagination
        $totalQuery = clone $queryBuilder;
        $total = $totalQuery
            ->select('COUNT(o.id)')
            ->getQuery()
            ->getSingleScalarResult();

        // Get orders with relations
        $orders = $queryBuilder
            ->addSelect('oi', 'p', 'c')
            ->leftJoin('o.orderItems', 'oi')
            ->leftJoin('oi.product', 'p')
            ->leftJoin('o.customer', 'c')
            ->getQuery()
            ->getResult();

        return [
            'orders' => $orders,
            'total' => (int) $total,
        ];
    }

    /**
     * Get order with detailed information
     * 
     * @param Order $order
     * @return array Order data with relations
     */
    public function getOrderWithDetails(Order $order): array
    {
        // Eager load all necessary relations
        $this->entityManager->refresh($order);
        
        return [
            'order' => $order,
            'items' => $order->getOrderItems()->toArray(),
            'customer' => $order->getCustomer(),
            'shipping_address' => $order->getShippingAddress(),
            'billing_address' => $order->getBillingAddress(),
            'payment_history' => $order->getPaymentHistory(),
            'status_history' => $order->getStatusHistory(),
            'calculated_totals' => $this->calculateOrderTotals($order),
        ];
    }

    /**
     * Create new order with comprehensive validation
     * 
     * @param CreateOrderRequest $request Order creation data
     * @param User $customer Customer placing the order
     * @return Order Created order
     * @throws InsufficientStockException
     * @throws \InvalidArgumentException
     */
    public function createOrder(CreateOrderRequest $request, User $customer): Order
    {
        $this->entityManager->beginTransaction();
        
        try {
            // Validate order items and check stock
            $this->validateOrderItems($request->items);
            
            // Create order entity
            $order = new Order();
            $order->setCustomer($customer);
            $order->setStatus(Order::STATUS_PENDING);
            $order->setOrderNumber($this->generateOrderNumber());
            $order->setCurrency($request->currency ?? 'USD');
            
            // Set addresses
            if ($request->shippingAddress) {
                $order->setShippingAddress($request->shippingAddress);
            }
            
            if ($request->billingAddress) {
                $order->setBillingAddress($request->billingAddress);
            }

            // Create order items
            $subtotal = 0;
            foreach ($request->items as $itemData) {
                $product = $this->productRepository->find($itemData['product_id']);
                if (!$product) {
                    throw new \InvalidArgumentException("Product {$itemData['product_id']} not found");
                }

                $orderItem = new OrderItem();
                $orderItem->setOrder($order);
                $orderItem->setProduct($product);
                $orderItem->setQuantity($itemData['quantity']);
                
                // Calculate pricing
                $unitPrice = $this->pricingService->calculateUnitPrice(
                    $product,
                    $customer,
                    $itemData['quantity']
                );
                
                $orderItem->setUnitPrice($unitPrice);
                $orderItem->setTotalPrice($unitPrice * $itemData['quantity']);
                
                $order->addOrderItem($orderItem);
                $subtotal += $orderItem->getTotalPrice();
                
                // Reserve inventory
                $this->inventoryService->reserveStock(
                    $product,
                    $itemData['quantity'],
                    $order->getOrderNumber()
                );
            }

            // Calculate totals
            $order->setSubtotal($subtotal);
            
            // Calculate tax
            $taxAmount = $this->taxService->calculateTax(
                $order,
                $order->getShippingAddress()
            );
            $order->setTaxAmount($taxAmount);
            
            // Calculate shipping
            $shippingAmount = $this->shippingService->calculateShipping(
                $order,
                $request->shippingMethod ?? 'standard'
            );
            $order->setShippingAmount($shippingAmount);
            
            // Apply discounts if any
            $discountAmount = 0;
            if ($request->couponCode) {
                $discountAmount = $this->applyCoupon($order, $request->couponCode);
            }
            $order->setDiscountAmount($discountAmount);
            
            // Set final total
            $total = $subtotal + $taxAmount + $shippingAmount - $discountAmount;
            $order->setTotalAmount($total);
            
            // Set metadata
            $order->setNotes($request->notes);
            $order->setMetadata($request->metadata ?? []);
            
            $this->entityManager->persist($order);
            $this->entityManager->flush();
            $this->entityManager->commit();

            // Dispatch event
            $this->eventDispatcher->dispatch(
                new OrderCreatedEvent($order),
                OrderCreatedEvent::NAME
            );

            $this->logger->info('Order created successfully', [
                'order_id' => $order->getId(),
                'order_number' => $order->getOrderNumber(),
                'customer_id' => $customer->getId(),
                'total_amount' => $order->getTotalAmount(),
            ]);

            return $order;

        } catch (\Exception $e) {
            $this->entityManager->rollback();
            
            $this->logger->error('Failed to create order', [
                'error' => $e->getMessage(),
                'customer_id' => $customer->getId(),
                'request_data' => $request,
            ]);
            
            throw $e;
        }
    }

    /**
     * Update existing order
     * 
     * @param Order $order Order to update
     * @param UpdateOrderRequest $request Update data
     * @return Order Updated order
     * @throws InvalidOrderStateException
     */
    public function updateOrder(Order $order, UpdateOrderRequest $request): Order
    {
        // Validate order can be updated
        if (!$order->canBeUpdated()) {
            throw new InvalidOrderStateException(
                "Order {$order->getOrderNumber()} cannot be updated in current state: {$order->getStatus()}"
            );
        }

        $this->entityManager->beginTransaction();
        
        try {
            $originalStatus = $order->getStatus();
            
            // Update allowed fields
            if ($request->status && $request->status !== $originalStatus) {
                $this->validateStatusTransition($order, $request->status);
                $order->setStatus($request->status);
                
                // Add status history entry
                $order->addStatusHistory([
                    'from_status' => $originalStatus,
                    'to_status' => $request->status,
                    'changed_at' => new \DateTimeImmutable(),
                    'changed_by' => $request->updatedBy,
                    'reason' => $request->statusChangeReason,
                ]);
            }
            
            if ($request->notes !== null) {
                $order->setNotes($request->notes);
            }
            
            if ($request->shippingAddress) {
                $order->setShippingAddress($request->shippingAddress);
            }
            
            if ($request->metadata) {
                $order->setMetadata(array_merge($order->getMetadata(), $request->metadata));
            }

            $order->setUpdatedAt(new \DateTimeImmutable());
            
            $this->entityManager->flush();
            $this->entityManager->commit();

            // Dispatch event if status changed
            if ($request->status && $request->status !== $originalStatus) {
                $this->eventDispatcher->dispatch(
                    new OrderUpdatedEvent($order, $originalStatus, $request->status),
                    OrderUpdatedEvent::NAME
                );
            }

            return $order;

        } catch (\Exception $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Cancel order with reason tracking
     * 
     * @param Order $order Order to cancel
     * @param string $reason Cancellation reason
     * @return Order Cancelled order
     * @throws InvalidOrderStateException
     */
    public function cancelOrder(Order $order, string $reason): Order
    {
        if (!$order->canBeCancelled()) {
            throw new InvalidOrderStateException(
                "Order {$order->getOrderNumber()} cannot be cancelled in current state: {$order->getStatus()}"
            );
        }

        $this->entityManager->beginTransaction();
        
        try {
            $originalStatus = $order->getStatus();
            
            // Update order status
            $order->setStatus(Order::STATUS_CANCELLED);
            $order->setCancelledAt(new \DateTimeImmutable());
            $order->setCancellationReason($reason);
            
            // Add status history
            $order->addStatusHistory([
                'from_status' => $originalStatus,
                'to_status' => Order::STATUS_CANCELLED,
                'changed_at' => new \DateTimeImmutable(),
                'reason' => $reason,
            ]);
            
            // Release reserved inventory
            foreach ($order->getOrderItems() as $item) {
                $this->inventoryService->releaseReservedStock(
                    $item->getProduct(),
                    $item->getQuantity(),
                    $order->getOrderNumber()
                );
            }
            
            $this->entityManager->flush();
            $this->entityManager->commit();

            // Dispatch event
            $this->eventDispatcher->dispatch(
                new OrderCancelledEvent($order, $reason),
                OrderCancelledEvent::NAME
            );

            return $order;

        } catch (\Exception $e) {
            $this->entityManager->rollback();
            throw $e;
        }
    }

    /**
     * Validate order items and stock availability
     * 
     * @param array $items Order items to validate
     * @throws InsufficientStockException
     * @throws \InvalidArgumentException
     */
    private function validateOrderItems(array $items): void
    {
        if (empty($items)) {
            throw new \InvalidArgumentException('Order must contain at least one item');
        }

        foreach ($items as $item) {
            if (!isset($item['product_id'], $item['quantity'])) {
                throw new \InvalidArgumentException('Each item must have product_id and quantity');
            }

            if ($item['quantity'] <= 0) {
                throw new \InvalidArgumentException('Item quantity must be greater than 0');
            }

            $product = $this->productRepository->find($item['product_id']);
            if (!$product) {
                throw new \InvalidArgumentException("Product {$item['product_id']} not found");
            }

            if (!$product->isActive()) {
                throw new \InvalidArgumentException("Product {$product->getName()} is not available");
            }

            // Check stock availability
            if (!$this->inventoryService->isStockAvailable($product, $item['quantity'])) {
                throw new InsufficientStockException(
                    "Insufficient stock for product {$product->getName()}. Requested: {$item['quantity']}, Available: {$product->getStockQuantity()}"
                );
            }
        }
    }

    /**
     * Validate status transition
     * 
     * @param Order $order
     * @param string $newStatus
     * @throws InvalidOrderStateException
     */
    private function validateStatusTransition(Order $order, string $newStatus): void
    {
        $allowedTransitions = Order::getAllowedStatusTransitions();
        $currentStatus = $order->getStatus();
        
        if (!isset($allowedTransitions[$currentStatus]) || 
            !in_array($newStatus, $allowedTransitions[$currentStatus])) {
            throw new InvalidOrderStateException(
                "Invalid status transition from {$currentStatus} to {$newStatus}"
            );
        }
    }

    /**
     * Generate unique order number
     * 
     * @return string
     */
    private function generateOrderNumber(): string
    {
        $prefix = 'ORD';
        $timestamp = date('Ymd');
        $random = strtoupper(substr(uniqid(), -6));
        
        return "{$prefix}-{$timestamp}-{$random}";
    }

    /**
     * Calculate order totals
     * 
     * @param Order $order
     * @return array
     */
    private function calculateOrderTotals(Order $order): array
    {
        return [
            'subtotal' => $order->getSubtotal(),
            'tax_amount' => $order->getTaxAmount(),
            'shipping_amount' => $order->getShippingAmount(),
            'discount_amount' => $order->getDiscountAmount(),
            'total_amount' => $order->getTotalAmount(),
            'items_count' => $order->getOrderItems()->count(),
            'total_quantity' => $order->getTotalQuantity(),
        ];
    }

    /**
     * Apply coupon to order
     * 
     * @param Order $order
     * @param string $couponCode
     * @return float Discount amount
     */
    private function applyCoupon(Order $order, string $couponCode): float
    {
        // Implementation would involve coupon validation and discount calculation
        // This is a simplified version
        return 0.0;
    }
}