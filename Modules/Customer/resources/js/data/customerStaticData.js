/*
 * =====================================================================
 * CHỨC NĂNG FILE: Cấu hình tĩnh & factory form mặc định cho module Customer.
 * =====================================================================
 *
 * Lưu các hằng số dùng cho giao diện Tạo khách hàng (danh sách trạng thái
 * khách hàng kèm màu Vuetify và hàm tạo state form mặc định).
 *
 * CÁC HÀM/HẰNG SỐ EXPORT:
 * - CUSTOMER_STATUS_OPTIONS: danh sách trạng thái `is_active` kèm màu theme.
 * - createDefaultCustomerForm(): tạo object state mặc định khớp schema 8 cột.
 *
 * INPUT/OUTPUT CỦA FILE (tổng thể):
 * - INPUT : không.
 * - OUTPUT: hằng số & factory thuần cho `CustomerCreate` và các card con.
 * =====================================================================
 */
/* eslint-disable camelcase */

export const CUSTOMER_STATUS_OPTIONS = [
  { title: 'Đang hoạt động', value: true, color: 'success' },
  { title: 'Ngưng hoạt động', value: false, color: 'secondary' },
]

/**
 * CHỨC NĂNG: Tạo object state mặc định cho biểu mẫu tạo khách hàng.
 * INPUT: không. OUTPUT: Object.
 */
export function createDefaultCustomerForm() {
  return {
    name: '',
    brand_name: '',
    phone: '',
    address: '',
    note: '',
    is_active: true,
    last_order: '',
    avatar_media_id: null,
    avatar_url: '',
  }
}
