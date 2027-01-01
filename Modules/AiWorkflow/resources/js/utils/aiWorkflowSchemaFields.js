/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuyển đổi giá trị form schema, giữ nguyên biến nội suy.
 * CÁC HÀM/METHOD TRONG FILE: formatAiWorkflowField, parseAiWorkflowField,
 * aiWorkflowFieldOptions, aiWorkflowFieldDefaults.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Schema và dữ liệu JSON → giá trị form/patch.
 * =====================================================================
 */

/** INPUT: schema trường và giá trị lưu. OUTPUT: giá trị hiển thị, không sửa nguồn. */
export function formatAiWorkflowField(field, value) {
  if (field.type === 'tags' && Array.isArray(value))
    return value.join(', ')

  if (value !== null && typeof value === 'object')
    return JSON.stringify(value)

  return value ?? ''
}

/** INPUT: schema và nội dung nhập. OUTPUT: số/mảng/JSON hoặc chuỗi; JSON lỗi giữ nguyên. */
export function parseAiWorkflowField(field, value) {
  const raw = String(value ?? '')
  const interpolation = raw.includes('{{') && raw.includes('}}')
  if (field.type === 'boolean')
    return Boolean(value)

  if (field.type === 'tags')
    return interpolation && !raw.includes(',') ? raw : raw.split(',').map(item => item.trim()).filter(Boolean)

  if (['number', 'integer'].includes(field.type) && raw.trim() && Number.isFinite(Number(raw)))
    return Number(raw)

  if (field.type === 'json') {
    try {
      return JSON.parse(raw)
    } catch {
      // Chưa hoàn tất JSON: giữ nguyên nháp để người dùng tiếp tục nhập.
    }
  }

  return field.type === 'select' ? value : raw
}

/** INPUT: options chuỗi hoặc object. OUTPUT: danh sách label/value cho AppSelect. */
export function aiWorkflowFieldOptions(field) {
  return (Array.isArray(field.options) ? field.options : []).map(option =>
    option !== null && typeof option === 'object'
      ? { value: option.value, label: option.label ?? String(option.value) }
      : { value: option, label: String(option) },
  )
}

/** INPUT: workflow_fields. OUTPUT: bản sao defaults, kể cả false/0; bỏ null/undefined. */
export function aiWorkflowFieldDefaults(fields = []) {
  return Object.fromEntries(fields.filter(field => field.default !== undefined && field.default !== null)
    .map(field => [field.key, JSON.parse(JSON.stringify(field.default))]))
}
