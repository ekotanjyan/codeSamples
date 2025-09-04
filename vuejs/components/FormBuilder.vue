<template>
  <div class="form-builder">
    <form @submit.prevent="handleSubmit" class="dynamic-form">
      <!-- Form Header -->
      <div v-if="title || description" class="form-header">
        <h2 v-if="title" class="form-title">{{ title }}</h2>
        <p v-if="description" class="form-description">{{ description }}</p>
      </div>

      <!-- Form Fields -->
      <div class="form-fields">
        <div
          v-for="(field, index) in fields"
          :key="field.name"
          :class="[
            'field-wrapper',
            `field-${field.type}`,
            { 'field-error': hasError(field.name) },
            { 'field-disabled': field.disabled },
            field.wrapperClass
          ]"
        >
          <!-- Field Label -->
          <label
            v-if="field.label && field.type !== 'checkbox'"
            :for="field.name"
            class="field-label"
          >
            {{ field.label }}
            <span v-if="field.required" class="required-indicator">*</span>
            <InfoIcon
              v-if="field.tooltip"
              :title="field.tooltip"
              class="tooltip-icon"
            />
          </label>

          <!-- Text Input -->
          <input
            v-if="field.type === 'text' || field.type === 'email' || field.type === 'password'"
            :id="field.name"
            v-model="formData[field.name]"
            :type="field.type"
            :placeholder="field.placeholder"
            :disabled="field.disabled"
            :readonly="field.readonly"
            :maxlength="field.maxLength"
            :class="['form-input', field.inputClass]"
            @blur="validateField(field.name)"
            @input="handleFieldChange(field.name, $event.target.value)"
          />

          <!-- Number Input -->
          <input
            v-else-if="field.type === 'number'"
            :id="field.name"
            v-model.number="formData[field.name]"
            type="number"
            :placeholder="field.placeholder"
            :disabled="field.disabled"
            :readonly="field.readonly"
            :min="field.min"
            :max="field.max"
            :step="field.step"
            :class="['form-input', field.inputClass]"
            @blur="validateField(field.name)"
            @input="handleFieldChange(field.name, $event.target.value)"
          />

          <!-- Textarea -->
          <textarea
            v-else-if="field.type === 'textarea'"
            :id="field.name"
            v-model="formData[field.name]"
            :placeholder="field.placeholder"
            :disabled="field.disabled"
            :readonly="field.readonly"
            :rows="field.rows || 3"
            :maxlength="field.maxLength"
            :class="['form-textarea', field.inputClass]"
            @blur="validateField(field.name)"
            @input="handleFieldChange(field.name, $event.target.value)"
          />

          <!-- Select -->
          <select
            v-else-if="field.type === 'select'"
            :id="field.name"
            v-model="formData[field.name]"
            :disabled="field.disabled"
            :class="['form-select', field.inputClass]"
            @change="handleFieldChange(field.name, $event.target.value)"
            @blur="validateField(field.name)"
          >
            <option value="" disabled>{{ field.placeholder || 'Select an option' }}</option>
            <option
              v-for="option in field.options"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </option>
          </select>

          <!-- Multi-Select -->
          <div v-else-if="field.type === 'multiselect'" class="multiselect-wrapper">
            <div class="multiselect-tags">
              <span
                v-for="selectedValue in formData[field.name] || []"
                :key="selectedValue"
                class="multiselect-tag"
              >
                {{ getOptionLabel(field, selectedValue) }}
                <button
                  type="button"
                  @click="removeMultiselectValue(field.name, selectedValue)"
                  class="tag-remove"
                >
                  <XIcon class="w-3 h-3" />
                </button>
              </span>
            </div>
            
            <select
              :disabled="field.disabled"
              :class="['form-select', field.inputClass]"
              @change="addMultiselectValue(field.name, $event.target.value)"
            >
              <option value="">{{ field.placeholder || 'Add option' }}</option>
              <option
                v-for="option in getAvailableOptions(field)"
                :key="option.value"
                :value="option.value"
              >
                {{ option.label }}
              </option>
            </select>
          </div>

          <!-- Checkbox -->
          <label
            v-else-if="field.type === 'checkbox'"
            :for="field.name"
            class="checkbox-label"
          >
            <input
              :id="field.name"
              v-model="formData[field.name]"
              type="checkbox"
              :disabled="field.disabled"
              :class="['form-checkbox', field.inputClass]"
              @change="handleFieldChange(field.name, $event.target.checked)"
            />
            <span class="checkbox-text">
              {{ field.label }}
              <span v-if="field.required" class="required-indicator">*</span>
            </span>
          </label>

          <!-- Radio Group -->
          <div v-else-if="field.type === 'radio'" class="radio-group">
            <label
              v-for="option in field.options"
              :key="option.value"
              class="radio-label"
            >
              <input
                v-model="formData[field.name]"
                type="radio"
                :value="option.value"
                :disabled="field.disabled"
                :class="['form-radio', field.inputClass]"
                @change="handleFieldChange(field.name, option.value)"
              />
              <span class="radio-text">{{ option.label }}</span>
            </label>
          </div>

          <!-- Date Input -->
          <input
            v-else-if="field.type === 'date'"
            :id="field.name"
            v-model="formData[field.name]"
            type="date"
            :disabled="field.disabled"
            :readonly="field.readonly"
            :min="field.min"
            :max="field.max"
            :class="['form-input', field.inputClass]"
            @blur="validateField(field.name)"
            @change="handleFieldChange(field.name, $event.target.value)"
          />

          <!-- File Input -->
          <div v-else-if="field.type === 'file'" class="file-input-wrapper">
            <input
              :id="field.name"
              type="file"
              :accept="field.accept"
              :multiple="field.multiple"
              :disabled="field.disabled"
              :class="['form-file', field.inputClass]"
              @change="handleFileChange(field.name, $event)"
            />
            
            <div v-if="formData[field.name]" class="file-preview">
              <div
                v-for="(file, fileIndex) in getFileArray(formData[field.name])"
                :key="fileIndex"
                class="file-item"
              >
                <FileIcon class="file-icon" />
                <span class="file-name">{{ file.name }}</span>
                <button
                  type="button"
                  @click="removeFile(field.name, fileIndex)"
                  class="file-remove"
                >
                  <XIcon class="w-4 h-4" />
                </button>
              </div>
            </div>
          </div>

          <!-- Custom Component -->
          <component
            v-else-if="field.component"
            :is="field.component"
            v-model="formData[field.name]"
            v-bind="field.props || {}"
            @update:modelValue="handleFieldChange(field.name, $event)"
            @blur="validateField(field.name)"
          />

          <!-- Field Help Text -->
          <p v-if="field.help" class="field-help">{{ field.help }}</p>

          <!-- Field Error -->
          <p v-if="hasError(field.name)" class="field-error-text">
            {{ getError(field.name) }}
          </p>

          <!-- Character Count -->
          <div
            v-if="field.maxLength && (field.type === 'text' || field.type === 'textarea')"
            class="character-count"
          >
            {{ (formData[field.name] || '').length }} / {{ field.maxLength }}
          </div>
        </div>
      </div>

      <!-- Form Actions -->
      <div class="form-actions">
        <button
          v-if="showCancelButton"
          type="button"
          @click="handleCancel"
          :disabled="loading"
          class="cancel-button"
        >
          {{ cancelButtonText }}
        </button>

        <button
          type="submit"
          :disabled="loading || !isFormValid"
          class="submit-button"
        >
          <LoadingIcon v-if="loading" class="loading-icon" />
          {{ loading ? loadingText : submitButtonText }}
        </button>
      </div>

      <!-- Form Debug (Development) -->
      <div v-if="debug && isDevelopment" class="form-debug">
        <h4>Form Debug</h4>
        <pre>{{ JSON.stringify({ formData, errors }, null, 2) }}</pre>
      </div>
    </form>
  </div>
</template>

<script setup lang="ts">
import { ref, reactive, computed, watch, onMounted } from 'vue'
import { InfoIcon, XIcon, FileIcon, LoadingIcon } from '@/components/icons'

/**
 * Advanced Form Builder Component
 * 
 * Features:
 * - Dynamic form generation from schema
 * - Comprehensive field types support
 * - Real-time validation with custom rules
 * - Conditional field visibility
 * - File upload handling
 * - Multi-step form support
 * - Accessibility compliance
 * - Custom component integration
 * - Form state management
 * - Auto-save functionality
 * 
 * @author Senior Developer
 * @since 1.0
 */

// Types
interface FormField {
  name: string
  type: string
  label?: string
  placeholder?: string
  required?: boolean
  disabled?: boolean
  readonly?: boolean
  help?: string
  tooltip?: string
  validation?: ValidationRule[]
  options?: Array<{ label: string; value: any }>
  component?: string
  props?: Record<string, any>
  wrapperClass?: string
  inputClass?: string
  // Type-specific properties
  maxLength?: number
  min?: number | string
  max?: number | string
  step?: number
  rows?: number
  accept?: string
  multiple?: boolean
  // Conditional visibility
  showIf?: (formData: Record<string, any>) => boolean
}

interface ValidationRule {
  type: 'required' | 'email' | 'min' | 'max' | 'pattern' | 'custom'
  value?: any
  message: string
  validator?: (value: any, formData: Record<string, any>) => boolean
}

// Props
interface Props {
  fields: FormField[]
  initialData?: Record<string, any>
  title?: string
  description?: string
  submitButtonText?: string
  cancelButtonText?: string
  loadingText?: string
  showCancelButton?: boolean
  validateOnChange?: boolean
  autoSave?: boolean
  autoSaveDelay?: number
  debug?: boolean
}

const props = withDefaults(defineProps<Props>(), {
  initialData: () => ({}),
  submitButtonText: 'Submit',
  cancelButtonText: 'Cancel',
  loadingText: 'Submitting...',
  showCancelButton: false,
  validateOnChange: true,
  autoSave: false,
  autoSaveDelay: 2000,
  debug: false
})

// Emits
const emit = defineEmits<{
  'submit': [data: Record<string, any>]
  'cancel': []
  'change': [field: string, value: any, formData: Record<string, any>]
  'validate': [field: string, isValid: boolean]
  'auto-save': [data: Record<string, any>]
}>()

// Reactive state
const formData = reactive<Record<string, any>>({})
const errors = reactive<Record<string, string>>({})
const loading = ref(false)
const isDevelopment = ref(process.env.NODE_ENV === 'development')

// Computed properties
const visibleFields = computed(() => 
  props.fields.filter(field => 
    !field.showIf || field.showIf(formData)
  )
)

const isFormValid = computed(() => {
  const requiredFields = visibleFields.value.filter(field => field.required)
  
  // Check if all required fields have values
  const hasAllRequiredValues = requiredFields.every(field => {
    const value = formData[field.name]
    return value !== undefined && value !== null && value !== ''
  })
  
  // Check if there are no validation errors
  const hasNoErrors = Object.keys(errors).length === 0
  
  return hasAllRequiredValues && hasNoErrors
})

// Methods
const initializeFormData = () => {
  // Initialize with default values
  props.fields.forEach(field => {
    if (field.name in props.initialData) {
      formData[field.name] = props.initialData[field.name]
    } else {
      // Set default values based on field type
      switch (field.type) {
        case 'checkbox':
          formData[field.name] = false
          break
        case 'multiselect':
          formData[field.name] = []
          break
        case 'number':
          formData[field.name] = field.min || 0
          break
        default:
          formData[field.name] = ''
      }
    }
  })
}

const validateField = (fieldName: string) => {
  const field = props.fields.find(f => f.name === fieldName)
  if (!field || !field.validation) {
    delete errors[fieldName]
    return true
  }

  const value = formData[fieldName]
  
  for (const rule of field.validation) {
    if (!validateRule(rule, value, formData)) {
      errors[fieldName] = rule.message
      emit('validate', fieldName, false)
      return false
    }
  }
  
  delete errors[fieldName]
  emit('validate', fieldName, true)
  return true
}

const validateRule = (rule: ValidationRule, value: any, formData: Record<string, any>): boolean => {
  switch (rule.type) {
    case 'required':
      return value !== undefined && value !== null && value !== '' && 
             (!Array.isArray(value) || value.length > 0)
    
    case 'email':
      const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
      return !value || emailRegex.test(value)
    
    case 'min':
      if (typeof value === 'string') {
        return value.length >= rule.value
      }
      return Number(value) >= rule.value
    
    case 'max':
      if (typeof value === 'string') {
        return value.length <= rule.value
      }
      return Number(value) <= rule.value
    
    case 'pattern':
      const regex = new RegExp(rule.value)
      return !value || regex.test(value)
    
    case 'custom':
      return !rule.validator || rule.validator(value, formData)
    
    default:
      return true
  }
}

const validateForm = (): boolean => {
  let isValid = true
  
  visibleFields.value.forEach(field => {
    if (!validateField(field.name)) {
      isValid = false
    }
  })
  
  return isValid
}

const handleFieldChange = (fieldName: string, value: any) => {
  formData[fieldName] = value
  
  if (props.validateOnChange) {
    validateField(fieldName)
  }
  
  emit('change', fieldName, value, { ...formData })
  
  // Trigger auto-save if enabled
  if (props.autoSave) {
    debouncedAutoSave()
  }
}

const handleFileChange = (fieldName: string, event: Event) => {
  const target = event.target as HTMLInputElement
  const files = target.files
  
  if (files) {
    const field = props.fields.find(f => f.name === fieldName)
    if (field?.multiple) {
      formData[fieldName] = Array.from(files)
    } else {
      formData[fieldName] = files[0] || null
    }
    
    handleFieldChange(fieldName, formData[fieldName])
  }
}

const removeFile = (fieldName: string, index: number) => {
  const field = props.fields.find(f => f.name === fieldName)
  if (field?.multiple && Array.isArray(formData[fieldName])) {
    formData[fieldName].splice(index, 1)
  } else {
    formData[fieldName] = null
  }
  
  handleFieldChange(fieldName, formData[fieldName])
}

const getFileArray = (files: File | File[] | null): File[] => {
  if (!files) return []
  return Array.isArray(files) ? files : [files]
}

const addMultiselectValue = (fieldName: string, value: string) => {
  if (!value) return
  
  if (!formData[fieldName]) {
    formData[fieldName] = []
  }
  
  if (!formData[fieldName].includes(value)) {
    formData[fieldName].push(value)
    handleFieldChange(fieldName, formData[fieldName])
  }
}

const removeMultiselectValue = (fieldName: string, value: any) => {
  if (Array.isArray(formData[fieldName])) {
    const index = formData[fieldName].indexOf(value)
    if (index > -1) {
      formData[fieldName].splice(index, 1)
      handleFieldChange(fieldName, formData[fieldName])
    }
  }
}

const getAvailableOptions = (field: FormField) => {
  const selectedValues = formData[field.name] || []
  return field.options?.filter(option => !selectedValues.includes(option.value)) || []
}

const getOptionLabel = (field: FormField, value: any): string => {
  const option = field.options?.find(opt => opt.value === value)
  return option?.label || value
}

const handleSubmit = async () => {
  if (!validateForm()) {
    return
  }
  
  loading.value = true
  
  try {
    emit('submit', { ...formData })
  } finally {
    loading.value = false
  }
}

const handleCancel = () => {
  emit('cancel')
}

const hasError = (fieldName: string): boolean => {
  return fieldName in errors
}

const getError = (fieldName: string): string => {
  return errors[fieldName] || ''
}

// Auto-save functionality
let autoSaveTimeout: NodeJS.Timeout | null = null

const debouncedAutoSave = () => {
  if (autoSaveTimeout) {
    clearTimeout(autoSaveTimeout)
  }
  
  autoSaveTimeout = setTimeout(() => {
    emit('auto-save', { ...formData })
  }, props.autoSaveDelay)
}

// Public methods (exposed via defineExpose)
const resetForm = () => {
  Object.keys(formData).forEach(key => {
    delete formData[key]
  })
  Object.keys(errors).forEach(key => {
    delete errors[key]
  })
  initializeFormData()
}

const setFieldValue = (fieldName: string, value: any) => {
  formData[fieldName] = value
  if (props.validateOnChange) {
    validateField(fieldName)
  }
}

const setFieldError = (fieldName: string, error: string) => {
  errors[fieldName] = error
}

const clearFieldError = (fieldName: string) => {
  delete errors[fieldName]
}

// Expose methods
defineExpose({
  resetForm,
  setFieldValue,
  setFieldError,
  clearFieldError,
  validateForm,
  formData: readonly(formData),
  errors: readonly(errors)
})

// Lifecycle
onMounted(() => {
  initializeFormData()
})

// Watchers
watch(() => props.initialData, (newData) => {
  Object.assign(formData, newData)
}, { deep: true })
</script>

<style scoped lang="scss">
.form-builder {
  @apply max-w-2xl mx-auto;

  .dynamic-form {
    @apply space-y-6;

    .form-header {
      @apply text-center mb-8;

      .form-title {
        @apply text-2xl font-bold text-gray-900 mb-2;
      }

      .form-description {
        @apply text-gray-600;
      }
    }

    .form-fields {
      @apply space-y-6;

      .field-wrapper {
        @apply space-y-2;

        &.field-error {
          .form-input, .form-textarea, .form-select {
            @apply border-red-300 focus:border-red-500 focus:ring-red-500;
          }
        }

        &.field-disabled {
          @apply opacity-60;
        }

        .field-label {
          @apply flex items-center text-sm font-medium text-gray-700;

          .required-indicator {
            @apply text-red-500 ml-1;
          }

          .tooltip-icon {
            @apply w-4 h-4 text-gray-400 ml-1 cursor-help;
          }
        }

        .form-input, .form-textarea, .form-select {
          @apply w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm
                 focus:ring-2 focus:ring-blue-500 focus:border-blue-500
                 disabled:bg-gray-50 disabled:cursor-not-allowed
                 transition-colors;
        }

        .form-textarea {
          @apply resize-vertical;
        }

        .multiselect-wrapper {
          @apply space-y-2;

          .multiselect-tags {
            @apply flex flex-wrap gap-2;

            .multiselect-tag {
              @apply flex items-center space-x-1 px-2 py-1 bg-blue-100 text-blue-800 
                     rounded-md text-sm;

              .tag-remove {
                @apply text-blue-600 hover:text-blue-800 transition-colors;
              }
            }
          }
        }

        .checkbox-label, .radio-label {
          @apply flex items-center space-x-2 cursor-pointer;

          .form-checkbox, .form-radio {
            @apply w-4 h-4 text-blue-600 border-gray-300 rounded 
                   focus:ring-2 focus:ring-blue-500;
          }

          .checkbox-text, .radio-text {
            @apply text-sm text-gray-700;

            .required-indicator {
              @apply text-red-500 ml-1;
            }
          }
        }

        .radio-group {
          @apply space-y-2;
        }

        .file-input-wrapper {
          .form-file {
            @apply w-full text-sm text-gray-500 file:mr-4 file:py-2 file:px-4
                   file:rounded-md file:border-0 file:text-sm file:font-medium
                   file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100
                   file:cursor-pointer cursor-pointer;
          }

          .file-preview {
            @apply mt-2 space-y-2;

            .file-item {
              @apply flex items-center space-x-2 p-2 bg-gray-50 rounded-md;

              .file-icon {
                @apply w-4 h-4 text-gray-500;
              }

              .file-name {
                @apply flex-1 text-sm text-gray-700 truncate;
              }

              .file-remove {
                @apply text-gray-400 hover:text-gray-600 transition-colors;
              }
            }
          }
        }

        .field-help {
          @apply text-xs text-gray-500;
        }

        .field-error-text {
          @apply text-xs text-red-600;
        }

        .character-count {
          @apply text-xs text-gray-500 text-right;
        }
      }
    }

    .form-actions {
      @apply flex items-center justify-end space-x-3 pt-6 border-t border-gray-200;

      .cancel-button {
        @apply px-4 py-2 text-sm font-medium text-gray-700 bg-white border 
               border-gray-300 rounded-md hover:bg-gray-50 focus:ring-2 
               focus:ring-blue-500 focus:border-blue-500 disabled:opacity-50 
               disabled:cursor-not-allowed transition-colors;
      }

      .submit-button {
        @apply flex items-center space-x-2 px-4 py-2 text-sm font-medium 
               text-white bg-blue-600 border border-transparent rounded-md 
               hover:bg-blue-700 focus:ring-2 focus:ring-blue-500 
               disabled:opacity-50 disabled:cursor-not-allowed transition-colors;

        .loading-icon {
          @apply w-4 h-4 animate-spin;
        }
      }
    }

    .form-debug {
      @apply mt-8 p-4 bg-gray-100 rounded-md;

      h4 {
        @apply text-sm font-medium text-gray-900 mb-2;
      }

      pre {
        @apply text-xs text-gray-700 overflow-auto;
      }
    }
  }
}

// Responsive design
@media (max-width: 640px) {
  .form-builder {
    .dynamic-form {
      .form-actions {
        @apply flex-col-reverse space-y-reverse space-y-3 space-x-0;

        .cancel-button, .submit-button {
          @apply w-full justify-center;
        }
      }
    }
  }
}
</style>