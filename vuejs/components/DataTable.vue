<template>
  <div class="data-table-container">
    <!-- Table Header with Actions -->
    <div class="table-header">
      <div class="header-left">
        <h2 v-if="title" class="table-title">{{ title }}</h2>
        <p v-if="description" class="table-description">{{ description }}</p>
      </div>
      
      <div class="header-right">
        <div class="table-actions">
          <!-- Search -->
          <div class="search-wrapper">
            <SearchIcon class="search-icon" />
            <input
              v-model="searchQuery"
              type="text"
              :placeholder="searchPlaceholder"
              class="search-input"
              @input="debouncedSearch"
            />
          </div>

          <!-- Column Visibility -->
          <div class="column-toggle" v-if="allowColumnToggle">
            <button @click="showColumnMenu = !showColumnMenu" class="column-btn">
              <ColumnsIcon />
              Columns
            </button>
            
            <div v-if="showColumnMenu" class="column-menu" v-click-outside="() => showColumnMenu = false">
              <div
                v-for="column in columns"
                :key="column.key"
                class="column-item"
              >
                <label class="column-label">
                  <input
                    type="checkbox"
                    :checked="visibleColumns.includes(column.key)"
                    @change="toggleColumn(column.key)"
                  />
                  {{ column.title }}
                </label>
              </div>
            </div>
          </div>

          <!-- Export -->
          <div class="export-dropdown" v-if="allowExport">
            <button @click="showExportMenu = !showExportMenu" class="export-btn">
              <DownloadIcon />
              Export
            </button>
            
            <div v-if="showExportMenu" class="export-menu" v-click-outside="() => showExportMenu = false">
              <button @click="exportData('csv')" class="export-item">
                Export as CSV
              </button>
              <button @click="exportData('excel')" class="export-item">
                Export as Excel
              </button>
              <button @click="exportData('pdf')" class="export-item">
                Export as PDF
              </button>
            </div>
          </div>

          <!-- Refresh -->
          <button @click="refreshData" class="refresh-btn" :disabled="loading">
            <RefreshIcon :class="{ 'animate-spin': loading }" />
          </button>
        </div>
      </div>
    </div>

    <!-- Filters -->
    <div v-if="filters.length > 0" class="filters-section">
      <div class="filters-wrapper">
        <div
          v-for="filter in filters"
          :key="filter.key"
          class="filter-item"
        >
          <label class="filter-label">{{ filter.label }}</label>
          
          <!-- Text Filter -->
          <input
            v-if="filter.type === 'text'"
            v-model="filterValues[filter.key]"
            type="text"
            :placeholder="filter.placeholder"
            class="filter-input"
            @input="applyFilters"
          />
          
          <!-- Select Filter -->
          <select
            v-else-if="filter.type === 'select'"
            v-model="filterValues[filter.key]"
            class="filter-select"
            @change="applyFilters"
          >
            <option value="">All</option>
            <option
              v-for="option in filter.options"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </option>
          </select>
          
          <!-- Date Range Filter -->
          <div v-else-if="filter.type === 'daterange'" class="date-range-filter">
            <input
              v-model="filterValues[filter.key + '_from']"
              type="date"
              class="filter-input"
              @change="applyFilters"
            />
            <span>to</span>
            <input
              v-model="filterValues[filter.key + '_to']"
              type="date"
              class="filter-input"
              @change="applyFilters"
            />
          </div>
        </div>
        
        <button @click="clearFilters" class="clear-filters">
          Clear Filters
        </button>
      </div>
    </div>

    <!-- Selection Info -->
    <div v-if="selectedRows.length > 0" class="selection-info">
      <div class="selection-text">
        {{ selectedRows.length }} of {{ totalItems }} items selected
      </div>
      
      <div class="bulk-actions">
        <button
          v-for="action in bulkActions"
          :key="action.key"
          @click="handleBulkAction(action.key)"
          :class="['bulk-action-btn', action.variant || 'default']"
        >
          <component :is="action.icon" v-if="action.icon" class="w-4 h-4" />
          {{ action.label }}
        </button>
      </div>
    </div>

    <!-- Table -->
    <div class="table-wrapper">
      <table class="data-table">
        <thead>
          <tr>
            <!-- Select All -->
            <th v-if="selectable" class="select-column">
              <input
                type="checkbox"
                :checked="isAllSelected"
                :indeterminate="isIndeterminate"
                @change="toggleSelectAll"
                class="select-checkbox"
              />
            </th>
            
            <!-- Columns -->
            <th
              v-for="column in visibleColumnsData"
              :key="column.key"
              :class="[
                'table-header-cell',
                { 'sortable': column.sortable },
                { 'sorted': sortBy === column.key }
              ]"
              @click="column.sortable && handleSort(column.key)"
            >
              <div class="header-content">
                <span>{{ column.title }}</span>
                
                <div v-if="column.sortable" class="sort-icons">
                  <ChevronUpIcon
                    :class="[
                      'sort-icon',
                      { 'active': sortBy === column.key && sortOrder === 'asc' }
                    ]"
                  />
                  <ChevronDownIcon
                    :class="[
                      'sort-icon',
                      { 'active': sortBy === column.key && sortOrder === 'desc' }
                    ]"
                  />
                </div>
              </div>
            </th>
            
            <!-- Actions Column -->
            <th v-if="actions.length > 0" class="actions-column">
              Actions
            </th>
          </tr>
        </thead>
        
        <tbody>
          <!-- Loading State -->
          <tr v-if="loading">
            <td :colspan="totalColumns" class="loading-cell">
              <div class="loading-content">
                <div class="loading-spinner"></div>
                <span>Loading...</span>
              </div>
            </td>
          </tr>
          
          <!-- Empty State -->
          <tr v-else-if="!data.length">
            <td :colspan="totalColumns" class="empty-cell">
              <div class="empty-content">
                <component :is="emptyIcon" class="empty-icon" />
                <h3>{{ emptyTitle }}</h3>
                <p>{{ emptyMessage }}</p>
              </div>
            </td>
          </tr>
          
          <!-- Data Rows -->
          <tr
            v-else
            v-for="(row, index) in data"
            :key="getRowKey(row, index)"
            :class="[
              'table-row',
              { 'selected': selectedRows.includes(getRowKey(row, index)) },
              { 'clickable': rowClickable }
            ]"
            @click="handleRowClick(row, index)"
          >
            <!-- Select -->
            <td v-if="selectable" class="select-cell">
              <input
                type="checkbox"
                :checked="selectedRows.includes(getRowKey(row, index))"
                @change="toggleRowSelection(getRowKey(row, index))"
                @click.stop
                class="select-checkbox"
              />
            </td>
            
            <!-- Data Cells -->
            <td
              v-for="column in visibleColumnsData"
              :key="column.key"
              :class="['table-cell', column.align || 'left']"
            >
              <!-- Custom Slot -->
              <slot
                v-if="$slots[`cell-${column.key}`]"
                :name="`cell-${column.key}`"
                :row="row"
                :value="getCellValue(row, column.key)"
                :index="index"
              />
              
              <!-- Default Cell Rendering -->
              <div v-else class="cell-content">
                <component
                  :is="getCellComponent(column)"
                  :value="getCellValue(row, column.key)"
                  :row="row"
                  :column="column"
                />
              </div>
            </td>
            
            <!-- Actions -->
            <td v-if="actions.length > 0" class="actions-cell">
              <div class="row-actions">
                <button
                  v-for="action in getRowActions(row)"
                  :key="action.key"
                  @click.stop="handleRowAction(action.key, row, index)"
                  :class="['action-btn', action.variant || 'default']"
                  :disabled="action.disabled && action.disabled(row)"
                  :title="action.tooltip"
                >
                  <component :is="action.icon" v-if="action.icon" class="w-4 h-4" />
                  <span v-if="action.label">{{ action.label }}</span>
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Pagination -->
    <div v-if="pagination && totalItems > pageSize" class="pagination-wrapper">
      <div class="pagination-info">
        Showing {{ startItem }} to {{ endItem }} of {{ totalItems }} entries
      </div>
      
      <div class="pagination-controls">
        <button
          @click="goToPage(currentPage - 1)"
          :disabled="currentPage === 1"
          class="pagination-btn"
        >
          <ChevronLeftIcon />
          Previous
        </button>
        
        <div class="page-numbers">
          <button
            v-for="page in visiblePages"
            :key="page"
            @click="goToPage(page)"
            :class="[
              'page-btn',
              { 'active': page === currentPage }
            ]"
          >
            {{ page }}
          </button>
        </div>
        
        <button
          @click="goToPage(currentPage + 1)"
          :disabled="currentPage === totalPages"
          class="pagination-btn"
        >
          Next
          <ChevronRightIcon />
        </button>
      </div>
      
      <div class="page-size-selector">
        <label>Show:</label>
        <select v-model="pageSize" @change="handlePageSizeChange">
          <option v-for="size in pageSizeOptions" :key="size" :value="size">
            {{ size }}
          </option>
        </select>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref, computed, reactive, onMounted, watch } from 'vue'
import { debounce } from 'lodash-es'
import {
  SearchIcon,
  ColumnsIcon,
  DownloadIcon,
  RefreshIcon,
  ChevronUpIcon,
  ChevronDownIcon,
  ChevronLeftIcon,
  ChevronRightIcon,
  InboxIcon
} from '@/components/icons'

/**
 * Advanced Data Table Component
 * 
 * Features:
 * - Advanced sorting and filtering
 * - Column visibility toggle
 * - Row selection with bulk actions
 * - Pagination with customizable page sizes
 * - Export functionality (CSV, Excel, PDF)
 * - Responsive design
 * - Custom cell renderers
 * - Loading and empty states
 * - Keyboard navigation
 * - Accessibility support
 * 
 * @author Senior Developer
 * @since 1.0
 */

// Types
interface Column {
  key: string
  title: string
  sortable?: boolean
  align?: 'left' | 'center' | 'right'
  width?: string
  render?: (value: any, row: any) => string
  component?: string
}

interface Filter {
  key: string
  label: string
  type: 'text' | 'select' | 'daterange'
  placeholder?: string
  options?: Array<{ label: string; value: any }>
}

interface Action {
  key: string
  label?: string
  icon?: any
  variant?: 'default' | 'primary' | 'danger'
  disabled?: (row: any) => boolean
  visible?: (row: any) => boolean
  tooltip?: string
}

// Props
interface Props {
  data: any[]
  columns: Column[]
  loading?: boolean
  title?: string
  description?: string
  searchPlaceholder?: string
  selectable?: boolean
  rowClickable?: boolean
  pagination?: boolean
  pageSize?: number
  pageSizeOptions?: number[]
  filters?: Filter[]
  actions?: Action[]
  bulkActions?: Action[]
  allowColumnToggle?: boolean
  allowExport?: boolean
  emptyTitle?: string
  emptyMessage?: string
  emptyIcon?: any
  rowKey?: string | ((row: any, index: number) => string)
}

const props = withDefaults(defineProps<Props>(), {
  loading: false,
  searchPlaceholder: 'Search...',
  selectable: false,
  rowClickable: false,
  pagination: true,
  pageSize: 10,
  pageSizeOptions: () => [10, 25, 50, 100],
  filters: () => [],
  actions: () => [],
  bulkActions: () => [],
  allowColumnToggle: true,
  allowExport: true,
  emptyTitle: 'No data available',
  emptyMessage: 'There are no items to display',
  emptyIcon: InboxIcon,
  rowKey: 'id'
})

// Emits
const emit = defineEmits<{
  'row-click': [row: any, index: number]
  'row-action': [action: string, row: any, index: number]
  'bulk-action': [action: string, rows: any[]]
  'sort-change': [sortBy: string, sortOrder: 'asc' | 'desc']
  'filter-change': [filters: Record<string, any>]
  'page-change': [page: number, pageSize: number]
  'refresh': []
  'export': [format: string, data: any[]]
}>()

// Reactive state
const searchQuery = ref('')
const sortBy = ref('')
const sortOrder = ref<'asc' | 'desc'>('asc')
const currentPage = ref(1)
const selectedRows = ref<string[]>([])
const visibleColumns = ref<string[]>([])
const filterValues = reactive<Record<string, any>>({})
const showColumnMenu = ref(false)
const showExportMenu = ref(false)

// Computed properties
const visibleColumnsData = computed(() => 
  props.columns.filter(col => visibleColumns.value.includes(col.key))
)

const totalColumns = computed(() => {
  let count = visibleColumnsData.value.length
  if (props.selectable) count++
  if (props.actions.length > 0) count++
  return count
})

const totalItems = computed(() => props.data.length)

const totalPages = computed(() => 
  Math.ceil(totalItems.value / props.pageSize)
)

const startItem = computed(() => 
  (currentPage.value - 1) * props.pageSize + 1
)

const endItem = computed(() => 
  Math.min(currentPage.value * props.pageSize, totalItems.value)
)

const visiblePages = computed(() => {
  const pages = []
  const start = Math.max(1, currentPage.value - 2)
  const end = Math.min(totalPages.value, currentPage.value + 2)
  
  for (let i = start; i <= end; i++) {
    pages.push(i)
  }
  
  return pages
})

const isAllSelected = computed(() => 
  selectedRows.value.length === props.data.length && props.data.length > 0
)

const isIndeterminate = computed(() => 
  selectedRows.value.length > 0 && selectedRows.value.length < props.data.length
)

// Methods
const debouncedSearch = debounce(() => {
  currentPage.value = 1
  emit('filter-change', { search: searchQuery.value, ...filterValues })
}, 300)

const handleSort = (column: string) => {
  if (sortBy.value === column) {
    sortOrder.value = sortOrder.value === 'asc' ? 'desc' : 'asc'
  } else {
    sortBy.value = column
    sortOrder.value = 'asc'
  }
  
  emit('sort-change', sortBy.value, sortOrder.value)
}

const applyFilters = () => {
  currentPage.value = 1
  emit('filter-change', { search: searchQuery.value, ...filterValues })
}

const clearFilters = () => {
  searchQuery.value = ''
  Object.keys(filterValues).forEach(key => {
    filterValues[key] = ''
  })
  applyFilters()
}

const toggleColumn = (columnKey: string) => {
  const index = visibleColumns.value.indexOf(columnKey)
  if (index > -1) {
    visibleColumns.value.splice(index, 1)
  } else {
    visibleColumns.value.push(columnKey)
  }
}

const toggleSelectAll = () => {
  if (isAllSelected.value) {
    selectedRows.value = []
  } else {
    selectedRows.value = props.data.map((row, index) => getRowKey(row, index))
  }
}

const toggleRowSelection = (rowKey: string) => {
  const index = selectedRows.value.indexOf(rowKey)
  if (index > -1) {
    selectedRows.value.splice(index, 1)
  } else {
    selectedRows.value.push(rowKey)
  }
}

const handleRowClick = (row: any, index: number) => {
  if (props.rowClickable) {
    emit('row-click', row, index)
  }
}

const handleRowAction = (action: string, row: any, index: number) => {
  emit('row-action', action, row, index)
}

const handleBulkAction = (action: string) => {
  const selectedData = props.data.filter((row, index) => 
    selectedRows.value.includes(getRowKey(row, index))
  )
  emit('bulk-action', action, selectedData)
}

const goToPage = (page: number) => {
  if (page >= 1 && page <= totalPages.value) {
    currentPage.value = page
    emit('page-change', page, props.pageSize)
  }
}

const handlePageSizeChange = () => {
  currentPage.value = 1
  emit('page-change', 1, props.pageSize)
}

const refreshData = () => {
  emit('refresh')
}

const exportData = (format: string) => {
  emit('export', format, props.data)
  showExportMenu.value = false
}

const getRowKey = (row: any, index: number): string => {
  if (typeof props.rowKey === 'function') {
    return props.rowKey(row, index)
  }
  return row[props.rowKey] || index.toString()
}

const getCellValue = (row: any, key: string): any => {
  return key.split('.').reduce((obj, k) => obj?.[k], row)
}

const getCellComponent = (column: Column) => {
  return column.component || 'span'
}

const getRowActions = (row: any) => {
  return props.actions.filter(action => 
    !action.visible || action.visible(row)
  )
}

// Initialize
onMounted(() => {
  // Initialize visible columns
  visibleColumns.value = props.columns.map(col => col.key)
  
  // Initialize filter values
  props.filters.forEach(filter => {
    if (filter.type === 'daterange') {
      filterValues[filter.key + '_from'] = ''
      filterValues[filter.key + '_to'] = ''
    } else {
      filterValues[filter.key] = ''
    }
  })
})

// Watchers
watch(() => props.columns, () => {
  visibleColumns.value = props.columns.map(col => col.key)
}, { immediate: true })
</script>

<style scoped lang="scss">
.data-table-container {
  @apply bg-white rounded-lg shadow-sm border border-gray-200;

  .table-header {
    @apply flex items-center justify-between p-6 border-b border-gray-200;

    .header-left {
      .table-title {
        @apply text-xl font-semibold text-gray-900;
      }

      .table-description {
        @apply text-sm text-gray-600 mt-1;
      }
    }

    .header-right {
      .table-actions {
        @apply flex items-center space-x-3;

        .search-wrapper {
          @apply relative;

          .search-icon {
            @apply absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400 w-4 h-4;
          }

          .search-input {
            @apply pl-9 pr-3 py-2 border border-gray-300 rounded-md text-sm
                   focus:ring-2 focus:ring-blue-500 focus:border-transparent;
          }
        }

        .column-toggle, .export-dropdown {
          @apply relative;

          .column-btn, .export-btn {
            @apply flex items-center space-x-2 px-3 py-2 text-sm border border-gray-300 
                   rounded-md hover:bg-gray-50 transition-colors;
          }

          .column-menu, .export-menu {
            @apply absolute right-0 top-full mt-1 bg-white border border-gray-200 
                   rounded-md shadow-lg z-10 min-w-48;

            .column-item, .export-item {
              @apply block w-full px-3 py-2 text-sm text-left hover:bg-gray-50 
                     transition-colors;

              .column-label {
                @apply flex items-center space-x-2 cursor-pointer;
              }
            }
          }
        }

        .refresh-btn {
          @apply p-2 text-gray-600 hover:text-gray-800 transition-colors;
        }
      }
    }
  }

  .filters-section {
    @apply p-4 bg-gray-50 border-b border-gray-200;

    .filters-wrapper {
      @apply flex flex-wrap items-end gap-4;

      .filter-item {
        @apply flex flex-col space-y-1;

        .filter-label {
          @apply text-xs font-medium text-gray-700;
        }

        .filter-input, .filter-select {
          @apply px-3 py-2 border border-gray-300 rounded-md text-sm
                 focus:ring-2 focus:ring-blue-500 focus:border-transparent;
        }

        .date-range-filter {
          @apply flex items-center space-x-2;

          span {
            @apply text-sm text-gray-500;
          }
        }
      }

      .clear-filters {
        @apply px-3 py-2 text-sm text-gray-600 hover:text-gray-800 
               border border-gray-300 rounded-md hover:bg-gray-50 transition-colors;
      }
    }
  }

  .selection-info {
    @apply flex items-center justify-between p-4 bg-blue-50 border-b border-blue-200;

    .selection-text {
      @apply text-sm font-medium text-blue-900;
    }

    .bulk-actions {
      @apply flex items-center space-x-2;

      .bulk-action-btn {
        @apply flex items-center space-x-1 px-3 py-1 text-sm rounded-md transition-colors;

        &.default {
          @apply bg-white border border-gray-300 text-gray-700 hover:bg-gray-50;
        }

        &.primary {
          @apply bg-blue-600 text-white hover:bg-blue-700;
        }

        &.danger {
          @apply bg-red-600 text-white hover:bg-red-700;
        }
      }
    }
  }

  .table-wrapper {
    @apply overflow-x-auto;

    .data-table {
      @apply w-full;

      thead {
        @apply bg-gray-50;

        .table-header-cell {
          @apply px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider;

          &.sortable {
            @apply cursor-pointer hover:bg-gray-100 transition-colors;
          }

          .header-content {
            @apply flex items-center justify-between;

            .sort-icons {
              @apply flex flex-col;

              .sort-icon {
                @apply w-3 h-3 text-gray-400;

                &.active {
                  @apply text-gray-700;
                }
              }
            }
          }
        }

        .select-column, .actions-column {
          @apply w-12;
        }
      }

      tbody {
        @apply bg-white divide-y divide-gray-200;

        .table-row {
          @apply hover:bg-gray-50 transition-colors;

          &.selected {
            @apply bg-blue-50;
          }

          &.clickable {
            @apply cursor-pointer;
          }

          .table-cell {
            @apply px-6 py-4 whitespace-nowrap text-sm text-gray-900;

            &.left {
              @apply text-left;
            }

            &.center {
              @apply text-center;
            }

            &.right {
              @apply text-right;
            }
          }

          .select-cell {
            @apply px-6 py-4 whitespace-nowrap;
          }

          .actions-cell {
            @apply px-6 py-4 whitespace-nowrap;

            .row-actions {
              @apply flex items-center space-x-2;

              .action-btn {
                @apply flex items-center space-x-1 px-2 py-1 text-xs rounded transition-colors;

                &.default {
                  @apply text-gray-600 hover:text-gray-800 hover:bg-gray-100;
                }

                &.primary {
                  @apply text-blue-600 hover:text-blue-800 hover:bg-blue-100;
                }

                &.danger {
                  @apply text-red-600 hover:text-red-800 hover:bg-red-100;
                }

                &:disabled {
                  @apply opacity-50 cursor-not-allowed;
                }
              }
            }
          }
        }

        .loading-cell, .empty-cell {
          @apply px-6 py-12 text-center;

          .loading-content, .empty-content {
            @apply flex flex-col items-center space-y-3;

            .loading-spinner {
              @apply w-6 h-6 border-2 border-gray-200 border-t-blue-600 rounded-full animate-spin;
            }

            .empty-icon {
              @apply w-12 h-12 text-gray-400;
            }

            h3 {
              @apply text-lg font-medium text-gray-900;
            }

            p {
              @apply text-gray-600;
            }
          }
        }
      }
    }
  }

  .pagination-wrapper {
    @apply flex items-center justify-between p-4 border-t border-gray-200;

    .pagination-info {
      @apply text-sm text-gray-700;
    }

    .pagination-controls {
      @apply flex items-center space-x-2;

      .pagination-btn {
        @apply flex items-center space-x-1 px-3 py-2 text-sm border border-gray-300 
               rounded-md hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed 
               transition-colors;
      }

      .page-numbers {
        @apply flex items-center space-x-1;

        .page-btn {
          @apply px-3 py-2 text-sm border border-gray-300 rounded-md 
                 hover:bg-gray-50 transition-colors;

          &.active {
            @apply bg-blue-600 text-white border-blue-600;
          }
        }
      }
    }

    .page-size-selector {
      @apply flex items-center space-x-2 text-sm;

      select {
        @apply border border-gray-300 rounded-md px-2 py-1;
      }
    }
  }
}

// Responsive design
@media (max-width: 768px) {
  .data-table-container {
    .table-header {
      @apply flex-col items-stretch space-y-4;
    }

    .filters-section {
      .filters-wrapper {
        @apply flex-col items-stretch;
      }
    }

    .pagination-wrapper {
      @apply flex-col space-y-4;
    }
  }
}
</style>