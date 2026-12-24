/*
 * =====================================================================
 * CHỨC NĂNG FILE: Composable quản lý tra cứu, đồng bộ và chuyển chế độ Khách hàng cho `OrderCustomerCard`.
 * =====================================================================
 *
 * CÁC HÀM/COMPUTED TRONG FILE:
 * - useOrderCustomerLookup(options): khởi tạo state tìm kiếm khách hàng CRM, đồng bộ thông tin và chuyển mode mới/có sẵn.
 *
 * INPUT/OUTPUT CỦA COMPOSABLE:
 * - INPUT : { form (Ref/Model), mode (Function|Ref) }.
 * - OUTPUT: State `customerMode`, `customerSearch`, `mergedCustomerOptions`, `selectedCustomer` và các handler.
 * =====================================================================
 */
/* eslint-disable camelcase */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { orderApi } from '../services/orderApi'

/**
 * =====================================================================
 * CHỨC NĂNG: Chuẩn hóa nhãn hiển thị khách hàng dạng `Tên - Thương hiệu - SĐT`.
 * =====================================================================
 *
 * INPUT: customer (Object|null).
 * OUTPUT: string.
 * SIDE EFFECT: Không có.
 * =====================================================================
 */
function formatDisplayLabel(customer) {
  const name = String(customer?.name || '').trim()
  const brand = String(customer?.brand_name || '').trim()
  const phone = String(customer?.phone || '').trim()

  return [name, brand, phone].filter(Boolean).join(' - ')
}

/**
 * =====================================================================
 * CHỨC NĂNG: Điều phối state chọn khách hàng có sẵn hoặc tạo khách mới cho `OrderCustomerCard`.
 * =====================================================================
 *
 * INPUT: { form: Ref<Object>, getMode: Function }.
 * OUTPUT: Object chứa reactive state, computed và handlers.
 * SIDE EFFECT: Gọi `orderApi.lookupCustomers()` khi mount, mở menu hoặc thay đổi từ khóa; tự động focus ô tìm kiếm.
 * =====================================================================
 */
export function useOrderCustomerLookup({ form, getMode }) {
  const customerMode = shallowRef('existing')
  const hasTouchedMode = shallowRef(false)
  const customerSearch = shallowRef('')
  const customerSearchRef = ref(null)
  const customerOptions = ref([])
  const cachedSelectedCustomer = ref(null)
  const savedExistingDraft = ref(null)
  const savedNewDraft = ref(null)
  const lookupLoading = shallowRef(false)
  const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()
  let debounceTimer = null

  function formatLastOrder(value) {
    return formatDateTime(value, 'Chưa có đơn hàng')
  }

  const selectedCustomer = computed(() => {
    const cid = Number(form.value?.customer_id || 0)
    if (!cid)
      return null

    const fromOptions = customerOptions.value.find(c => Number(c.id) === cid)
    if (fromOptions)
      return fromOptions

    if (cachedSelectedCustomer.value && Number(cachedSelectedCustomer.value.id) === cid)
      return cachedSelectedCustomer.value

    return {
      id: cid,
      name: form.value.customer_name || `Khách hàng #${cid}`,
      brand_name: form.value.customer_brand_name || '',
      phone: form.value.customer_phone || '',
      address: form.value.customer_address || '',
      note: '',
      is_active: true,
      last_order: null,
    }
  })

  const mergedCustomerOptions = computed(() => {
    const byId = new Map()
    for (const item of customerOptions.value) {
      if (item?.id) {
        byId.set(Number(item.id), {
          ...item,
          display_label: formatDisplayLabel(item),
          _hiddenInList: false,
        })
      }
    }

    const current = selectedCustomer.value
    if (current?.id && !byId.has(Number(current.id))) {
      byId.set(Number(current.id), {
        ...current,
        display_label: formatDisplayLabel(current),
        _hiddenInList: Boolean(customerSearch.value.trim()),
      })
    }

    return Array.from(byId.values())
  })

  watch(
    () => [form.value.customer_id, form.value.customer_name, getMode()],
    async ([cid, cname, mode]) => {
      const numId = Number(cid || 0)

      if (!hasTouchedMode.value) {
        if (numId > 0)
          customerMode.value = 'existing'
        else if (mode === 'edit' && cname)
          customerMode.value = 'new'
      }

      if (numId > 0) {
        const fromList = customerOptions.value.find(c => Number(c.id) === numId)
        if (fromList) {
          cachedSelectedCustomer.value = fromList
          if (!form.value.customer_name)
            form.value.customer_name = fromList.name || ''
          if (!form.value.customer_phone)
            form.value.customer_phone = fromList.phone || ''
          if (!form.value.customer_address)
            form.value.customer_address = fromList.address || ''

          return
        }

        const alreadyDetailed = cachedSelectedCustomer.value
          && Number(cachedSelectedCustomer.value.id) === numId
          && cachedSelectedCustomer.value.last_order !== undefined

        if (!alreadyDetailed) {
          try {
            const res = await orderApi.lookupCustomers({ ids: String(numId) })
            if (Array.isArray(res?.items) && res.items[0]) {
              const loaded = res.items[0]

              cachedSelectedCustomer.value = loaded
              if (!form.value.customer_name)
                form.value.customer_name = loaded.name || ''
              if (!form.value.customer_phone)
                form.value.customer_phone = loaded.phone || ''
              if (!form.value.customer_address)
                form.value.customer_address = loaded.address || ''
            }
          } catch {
            // Bỏ qua nếu không tải được chi tiết bổ sung.
          }
        }
      } else {
        cachedSelectedCustomer.value = null
      }
    },
    { immediate: true },
  )

  async function fetchCustomers(keyword = '') {
    lookupLoading.value = true
    try {
      const res = await orderApi.lookupCustomers({ search: keyword, limit: 15 })

      customerOptions.value = Array.isArray(res?.items) ? res.items : []
    } catch {
      customerOptions.value = []
    } finally {
      lookupLoading.value = false
    }
  }

  function onSearchUpdate(val) {
    customerSearch.value = val || ''
    clearTimeout(debounceTimer)
    debounceTimer = setTimeout(() => {
      fetchCustomers(customerSearch.value)
    }, 250)
  }

  function focusCustomerSearch() {
    nextTick(() => {
      setTimeout(() => {
        const inputEl = customerSearchRef.value?.$el?.querySelector('input')
          || document.querySelector('.customer-menu-search input')

        inputEl?.focus()
      }, 60)
    })
  }

  function onMenuToggle(isOpen) {
    if (!isOpen)
      return

    if (customerSearch.value !== '') {
      customerSearch.value = ''
      fetchCustomers('')
    } else if (!customerOptions.value.length) {
      fetchCustomers('')
    }

    focusCustomerSearch()
  }

  function onModeChange(nextMode) {
    if (!nextMode || nextMode === customerMode.value)
      return

    hasTouchedMode.value = true
    customerMode.value = nextMode

    if (nextMode === 'new') {
      const prevSelected = selectedCustomer.value

      // Lưu tạm khách hàng có sẵn đã chọn để khôi phục nếu người dùng quay lại tab cũ.
      if (form.value.customer_id) {
        savedExistingDraft.value = {
          customer_id: Number(form.value.customer_id),
          customer_snapshot: prevSelected ? { ...prevSelected } : null,
          customer_name: form.value.customer_name || '',
          customer_brand_name: form.value.customer_brand_name || '',
          customer_phone: form.value.customer_phone || '',
          customer_address: form.value.customer_address || '',
          customer_note: form.value.customer_note || '',
        }
      }

      form.value.customer_id = null
      form.value.create_customer = true
      cachedSelectedCustomer.value = null

      if (savedNewDraft.value) {
        form.value.customer_name = savedNewDraft.value.customer_name
        form.value.customer_brand_name = savedNewDraft.value.customer_brand_name || ''
        form.value.customer_phone = savedNewDraft.value.customer_phone
        form.value.customer_address = savedNewDraft.value.customer_address
        form.value.customer_note = savedNewDraft.value.customer_note
      } else {
        form.value.customer_note = ''
        if (prevSelected) {
          form.value.customer_name = ''
          form.value.customer_brand_name = ''
          form.value.customer_phone = ''
          if (form.value.customer_address === (prevSelected.address || ''))
            form.value.customer_address = ''
        }
      }

      return
    }

    // Lưu tạm thông tin khách mới đang nhập trước khi quay lại tab khách có sẵn.
    savedNewDraft.value = {
      customer_name: form.value.customer_name || '',
      customer_brand_name: form.value.customer_brand_name || '',
      customer_phone: form.value.customer_phone || '',
      customer_address: form.value.customer_address || '',
      customer_note: form.value.customer_note || '',
    }

    form.value.create_customer = false

    if (savedExistingDraft.value?.customer_id) {
      const draft = savedExistingDraft.value

      cachedSelectedCustomer.value = draft.customer_snapshot ? { ...draft.customer_snapshot } : null
      form.value.customer_id = draft.customer_id
      form.value.customer_name = draft.customer_name
      form.value.customer_brand_name = draft.customer_brand_name || ''
      form.value.customer_phone = draft.customer_phone
      form.value.customer_address = draft.customer_address
      form.value.customer_note = draft.customer_note
    } else if (!form.value.customer_id) {
      form.value.customer_name = ''
      form.value.customer_brand_name = ''
      form.value.customer_phone = ''
      form.value.customer_note = ''
    }

    if (!customerOptions.value.length)
      fetchCustomers('')
  }

  function onSelectCustomer(customerId) {
    if (!customerId) {
      form.value.customer_id = null
      form.value.customer_name = ''
      form.value.customer_brand_name = ''
      form.value.customer_phone = ''
      form.value.customer_note = ''
      cachedSelectedCustomer.value = null
      savedExistingDraft.value = null

      return
    }

    form.value.customer_id = Number(customerId)
    form.value.create_customer = false

    const matched = mergedCustomerOptions.value.find(c => Number(c.id) === Number(customerId))
    if (matched) {
      cachedSelectedCustomer.value = matched
      form.value.customer_name = matched.name || ''
      form.value.customer_brand_name = matched.brand_name || ''
      form.value.customer_phone = matched.phone || ''
      form.value.customer_address = matched.address || ''
      form.value.customer_note = matched.note || ''
      savedExistingDraft.value = {
        customer_id: Number(matched.id),
        customer_snapshot: { ...matched },
        customer_name: form.value.customer_name,
        customer_brand_name: form.value.customer_brand_name,
        customer_phone: form.value.customer_phone,
        customer_address: form.value.customer_address,
        customer_note: form.value.customer_note,
      }
    }
  }

  onMounted(() => {
    ensureSiteDateFormat()
    fetchCustomers()
  })

  onBeforeUnmount(() => {
    clearTimeout(debounceTimer)
  })

  return {
    customerMode,
    customerSearch,
    customerSearchRef,
    lookupLoading,
    selectedCustomer,
    mergedCustomerOptions,
    formatLastOrder,
    onSearchUpdate,
    onMenuToggle,
    onModeChange,
    onSelectCustomer,
  }
}
