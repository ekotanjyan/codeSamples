<template>
  <div class="product-catalog">
    <!-- Advanced Search and Filters -->
    <div class="catalog-header">
      <div class="search-section">
        <div class="search-input-wrapper">
          <SearchIcon class="search-icon" />
          <input
            v-model="searchQuery"
            type="text"
            placeholder="Search products..."
            class="search-input"
            @input="debouncedSearch"
          />
          <button
            v-if="searchQuery"
            @click="clearSearch"
            class="clear-search"
          >
            <XIcon />
          </button>
        </div>
      </div>

      <div class="filters-section">
        <div class="filter-group">
          <label>Category</label>
          <select v-model="filters.category" @change="applyFilters">
            <option value="">All Categories</option>
            <option
              v-for="category in categories"
              :key="category.id"
              :value="category.id"
            >
              {{ category.name }}
            </option>
          </select>
        </div>

        <div class="filter-group">
          <label>Price Range</label>
          <div class="price-range">
            <input
              v-model.number="filters.priceMin"
              type="number"
              placeholder="Min"
              @input="applyFilters"
            />
            <span>-</span>
            <input
              v-model.number="filters.priceMax"
              type="number"
              placeholder="Max"
              @input="applyFilters"
            />
          </div>
        </div>

        <div class="filter-group">
          <label>Sort By</label>
          <select v-model="sortBy" @change="applySorting">
            <option value="name_asc">Name (A-Z)</option>
            <option value="name_desc">Name (Z-A)</option>
            <option value="price_asc">Price (Low to High)</option>
            <option value="price_desc">Price (High to Low)</option>
            <option value="created_desc">Newest First</option>
            <option value="popularity_desc">Most Popular</option>
          </select>
        </div>

        <button @click="resetFilters" class="reset-filters">
          Reset Filters
        </button>
      </div>
    </div>

    <!-- Loading State -->
    <div v-if="loading" class="loading-container">
      <div class="loading-spinner"></div>
      <p>Loading products...</p>
    </div>

    <!-- Error State -->
    <div v-else-if="error" class="error-container">
      <AlertTriangleIcon class="error-icon" />
      <h3>Error Loading Products</h3>
      <p>{{ error }}</p>
      <button @click="fetchProducts" class="retry-button">
        Try Again
      </button>
    </div>

    <!-- Empty State -->
    <div v-else-if="!products.length" class="empty-container">
      <PackageIcon class="empty-icon" />
      <h3>No Products Found</h3>
      <p>Try adjusting your search or filters</p>
    </div>

    <!-- Product Grid -->
    <div v-else class="products-grid">
      <TransitionGroup
        name="product"
        tag="div"
        class="grid-container"
      >
        <ProductCard
          v-for="product in products"
          :key="product.id"
          :product="product"
          :view-mode="viewMode"
          @add-to-cart="handleAddToCart"
          @add-to-wishlist="handleAddToWishlist"
          @quick-view="handleQuickView"
        />
      </TransitionGroup>
    </div>

    <!-- Pagination -->
    <div v-if="pagination.totalPages > 1" class="pagination-container">
      <Pagination
        :current-page="pagination.currentPage"
        :total-pages="pagination.totalPages"
        :total-items="pagination.totalItems"
        :per-page="pagination.perPage"
        @page-change="handlePageChange"
      />
    </div>

    <!-- Quick View Modal -->
    <QuickViewModal
      v-if="quickViewProduct"
      :product="quickViewProduct"
      @close="quickViewProduct = null"
      @add-to-cart="handleAddToCart"
    />

    <!-- View Mode Toggle -->
    <div class="view-controls">
      <button
        :class="{ active: viewMode === 'grid' }"
        @click="viewMode = 'grid'"
      >
        <GridIcon />
      </button>
      <button
        :class="{ active: viewMode === 'list' }"
        @click="viewMode = 'list'"
      >
        <ListIcon />
      </button>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref, reactive, computed, onMounted, watch } from 'vue'
import { debounce } from 'lodash-es'
import { useRouter, useRoute } from 'vue-router'
import { useProductStore } from '@/stores/productStore'
import { useCartStore } from '@/stores/cartStore'
import { useWishlistStore } from '@/stores/wishlistStore'
import { useNotificationStore } from '@/stores/notificationStore'
import ProductCard from './ProductCard.vue'
import Pagination from './Pagination.vue'
import QuickViewModal from './QuickViewModal.vue'
import {
  SearchIcon,
  XIcon,
  AlertTriangleIcon,
  PackageIcon,
  GridIcon,
  ListIcon
} from '@/components/icons'

/**
 * Advanced Product Catalog Component
 * 
 * Features:
 * - Real-time search with debouncing
 * - Advanced filtering and sorting
 * - Pagination with URL sync
 * - Multiple view modes (grid/list)
 * - Loading and error states
 * - Quick view functionality
 * - Cart and wishlist integration
 * - Responsive design
 * - Performance optimizations
 * 
 * @author Senior Developer
 * @since 1.0
 */

// Props
interface Props {
  categoryId?: number
  featured?: boolean
  limit?: number
}

const props = withDefaults(defineProps<Props>(), {
  categoryId: undefined,
  featured: false,
  limit: 20
})

// Stores
const productStore = useProductStore()
const cartStore = useCartStore()
const wishlistStore = useWishlistStore()
const notificationStore = useNotificationStore()

// Router
const router = useRouter()
const route = useRoute()

// Reactive state
const searchQuery = ref('')
const loading = ref(false)
const error = ref<string | null>(null)
const quickViewProduct = ref(null)
const viewMode = ref<'grid' | 'list'>('grid')

const filters = reactive({
  category: props.categoryId || '',
  priceMin: null as number | null,
  priceMax: null as number | null,
  inStock: true,
  rating: null as number | null
})

const sortBy = ref('created_desc')

const pagination = reactive({
  currentPage: 1,
  perPage: props.limit,
  totalItems: 0,
  totalPages: 0
})

// Computed properties
const products = computed(() => productStore.filteredProducts)
const categories = computed(() => productStore.categories)

const activeFiltersCount = computed(() => {
  let count = 0
  if (filters.category) count++
  if (filters.priceMin !== null) count++
  if (filters.priceMax !== null) count++
  if (filters.rating !== null) count++
  return count
})

// Methods
const fetchProducts = async () => {
  loading.value = true
  error.value = null

  try {
    const params = {
      page: pagination.currentPage,
      limit: pagination.perPage,
      search: searchQuery.value,
      category: filters.category,
      price_min: filters.priceMin,
      price_max: filters.priceMax,
      in_stock: filters.inStock,
      rating: filters.rating,
      sort: sortBy.value,
      featured: props.featured
    }

    const result = await productStore.fetchProducts(params)
    
    pagination.totalItems = result.total
    pagination.totalPages = Math.ceil(result.total / pagination.perPage)

    // Update URL with current filters
    updateURL()

  } catch (err) {
    error.value = err instanceof Error ? err.message : 'Failed to load products'
    notificationStore.addNotification({
      type: 'error',
      title: 'Error',
      message: 'Failed to load products. Please try again.'
    })
  } finally {
    loading.value = false
  }
}

const debouncedSearch = debounce(() => {
  pagination.currentPage = 1
  fetchProducts()
}, 300)

const applyFilters = () => {
  pagination.currentPage = 1
  fetchProducts()
}

const applySorting = () => {
  fetchProducts()
}

const resetFilters = () => {
  searchQuery.value = ''
  filters.category = ''
  filters.priceMin = null
  filters.priceMax = null
  filters.rating = null
  sortBy.value = 'created_desc'
  pagination.currentPage = 1
  fetchProducts()
}

const clearSearch = () => {
  searchQuery.value = ''
  debouncedSearch()
}

const handlePageChange = (page: number) => {
  pagination.currentPage = page
  fetchProducts()
  
  // Scroll to top
  window.scrollTo({ top: 0, behavior: 'smooth' })
}

const handleAddToCart = async (product: any, quantity = 1) => {
  try {
    await cartStore.addItem({
      productId: product.id,
      quantity,
      price: product.price
    })

    notificationStore.addNotification({
      type: 'success',
      title: 'Added to Cart',
      message: `${product.name} has been added to your cart`
    })
  } catch (err) {
    notificationStore.addNotification({
      type: 'error',
      title: 'Error',
      message: 'Failed to add item to cart'
    })
  }
}

const handleAddToWishlist = async (product: any) => {
  try {
    await wishlistStore.addItem(product.id)

    notificationStore.addNotification({
      type: 'success',
      title: 'Added to Wishlist',
      message: `${product.name} has been added to your wishlist`
    })
  } catch (err) {
    notificationStore.addNotification({
      type: 'error',
      title: 'Error',
      message: 'Failed to add item to wishlist'
    })
  }
}

const handleQuickView = (product: any) => {
  quickViewProduct.value = product
}

const updateURL = () => {
  const query: Record<string, any> = {}
  
  if (searchQuery.value) query.search = searchQuery.value
  if (filters.category) query.category = filters.category
  if (filters.priceMin !== null) query.price_min = filters.priceMin
  if (filters.priceMax !== null) query.price_max = filters.priceMax
  if (filters.rating !== null) query.rating = filters.rating
  if (sortBy.value !== 'created_desc') query.sort = sortBy.value
  if (pagination.currentPage > 1) query.page = pagination.currentPage

  router.replace({ query })
}

const loadFromURL = () => {
  const query = route.query
  
  if (query.search) searchQuery.value = query.search as string
  if (query.category) filters.category = query.category as string
  if (query.price_min) filters.priceMin = Number(query.price_min)
  if (query.price_max) filters.priceMax = Number(query.price_max)
  if (query.rating) filters.rating = Number(query.rating)
  if (query.sort) sortBy.value = query.sort as string
  if (query.page) pagination.currentPage = Number(query.page)
}

// Lifecycle
onMounted(async () => {
  // Load categories first
  await productStore.fetchCategories()
  
  // Load filters from URL
  loadFromURL()
  
  // Fetch initial products
  await fetchProducts()
})

// Watchers
watch(() => route.query, () => {
  loadFromURL()
  fetchProducts()
})

// Keyboard shortcuts
onMounted(() => {
  const handleKeydown = (event: KeyboardEvent) => {
    // Focus search on Ctrl/Cmd + K
    if ((event.ctrlKey || event.metaKey) && event.key === 'k') {
      event.preventDefault()
      const searchInput = document.querySelector('.search-input') as HTMLInputElement
      searchInput?.focus()
    }
  }

  document.addEventListener('keydown', handleKeydown)
  
  return () => {
    document.removeEventListener('keydown', handleKeydown)
  }
})
</script>

<style scoped lang="scss">
.product-catalog {
  @apply max-w-7xl mx-auto px-4 py-8;

  .catalog-header {
    @apply mb-8 space-y-6;

    .search-section {
      .search-input-wrapper {
        @apply relative max-w-md;

        .search-icon {
          @apply absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400 w-5 h-5;
        }

        .search-input {
          @apply w-full pl-10 pr-10 py-3 border border-gray-300 rounded-lg 
                 focus:ring-2 focus:ring-blue-500 focus:border-transparent
                 transition-all duration-200;
        }

        .clear-search {
          @apply absolute right-3 top-1/2 transform -translate-y-1/2 
                 text-gray-400 hover:text-gray-600 transition-colors;
        }
      }
    }

    .filters-section {
      @apply flex flex-wrap gap-4 items-end;

      .filter-group {
        @apply flex flex-col space-y-2;

        label {
          @apply text-sm font-medium text-gray-700;
        }

        select, input {
          @apply px-3 py-2 border border-gray-300 rounded-md 
                 focus:ring-2 focus:ring-blue-500 focus:border-transparent;
        }

        .price-range {
          @apply flex items-center space-x-2;

          input {
            @apply w-20;
          }

          span {
            @apply text-gray-500;
          }
        }
      }

      .reset-filters {
        @apply px-4 py-2 text-sm text-gray-600 hover:text-gray-800 
               border border-gray-300 rounded-md hover:bg-gray-50 
               transition-colors;
      }
    }
  }

  .loading-container {
    @apply flex flex-col items-center justify-center py-16 space-y-4;

    .loading-spinner {
      @apply w-8 h-8 border-4 border-blue-200 border-t-blue-600 rounded-full animate-spin;
    }
  }

  .error-container {
    @apply flex flex-col items-center justify-center py-16 space-y-4 text-center;

    .error-icon {
      @apply w-12 h-12 text-red-500;
    }

    h3 {
      @apply text-xl font-semibold text-gray-900;
    }

    p {
      @apply text-gray-600;
    }

    .retry-button {
      @apply px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700 
             transition-colors;
    }
  }

  .empty-container {
    @apply flex flex-col items-center justify-center py-16 space-y-4 text-center;

    .empty-icon {
      @apply w-12 h-12 text-gray-400;
    }

    h3 {
      @apply text-xl font-semibold text-gray-900;
    }

    p {
      @apply text-gray-600;
    }
  }

  .products-grid {
    .grid-container {
      @apply grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6;
    }
  }

  .pagination-container {
    @apply mt-12 flex justify-center;
  }

  .view-controls {
    @apply fixed bottom-6 right-6 flex space-x-2 bg-white rounded-lg shadow-lg p-2 z-10;

    button {
      @apply p-2 rounded-md transition-colors;

      &.active {
        @apply bg-blue-600 text-white;
      }

      &:not(.active) {
        @apply text-gray-600 hover:bg-gray-100;
      }
    }
  }
}

// Transitions
.product-enter-active,
.product-leave-active {
  transition: all 0.3s ease;
}

.product-enter-from {
  opacity: 0;
  transform: translateY(20px);
}

.product-leave-to {
  opacity: 0;
  transform: translateY(-20px);
}

.product-move {
  transition: transform 0.3s ease;
}

// Responsive design
@media (max-width: 768px) {
  .product-catalog {
    .catalog-header {
      .filters-section {
        @apply flex-col items-stretch;

        .filter-group {
          @apply w-full;
        }
      }
    }

    .products-grid {
      .grid-container {
        @apply grid-cols-1 sm:grid-cols-2;
      }
    }
  }
}
</style>