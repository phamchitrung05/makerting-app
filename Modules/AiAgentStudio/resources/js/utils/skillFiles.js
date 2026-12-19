/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tiện ích chuyển đổi & kiểm tra hợp lệ `files_json`
 * cho AI Agent Skill trên Frontend (khớp `ValidSkillFilesRule.php`).
 * =====================================================================
 */

export const MAX_SKILL_FILES = 20
export const MAX_SKILL_FILE_BYTES = 256 * 1024
export const MAX_SKILL_PATH_LENGTH = 200

const RELATIVE_PATH_PATTERN = /^[\w.-]+(?:\/[\w.-]+)*$/
const textEncoder = new TextEncoder()

let uidSeq = 0

/**
 * CHỨC NĂNG: Sinh khóa định danh tạm ổn định cho mỗi dòng file trong UI.
 * OUTPUT: string.
 */
export function nextSkillFileUid() {
  uidSeq += 1

  return `skill-file-${uidSeq}`
}

/**
 * CHỨC NĂNG: Tính đúng số byte UTF-8 (khớp `strlen()` bên PHP & `LoadSkill`).
 * INPUT: value (string). OUTPUT: number.
 */
export function getUtf8ByteLength(value) {
  return textEncoder.encode(String(value ?? '')).length
}

/**
 * CHỨC NĂNG: Định dạng byte sang nhãn KB dễ đọc.
 * INPUT: bytes (number). OUTPUT: string.
 */
export function formatFileSize(bytes) {
  if (!bytes)
    return '0 KB'
  if (bytes < 1024)
    return `${bytes} B`

  return `${(bytes / 1024).toFixed(1)} KB`
}

/**
 * CHỨC NĂNG: Kiểm tra đường dẫn tương đối POSIX an toàn, không traversal.
 * INPUT: path (string). OUTPUT: boolean.
 */
export function isValidSkillFilePath(path) {
  const raw = String(path ?? '')
  if (!raw || raw.trim() !== raw || raw.length > MAX_SKILL_PATH_LENGTH)
    return false
  if (!RELATIVE_PATH_PATTERN.test(raw))
    return false

  return raw.split('/').every(segment => segment !== '' && segment !== '.' && segment !== '..')
}

/**
 * CHỨC NĂNG: Làm sạch tên file upload từ máy thành segment ASCII an toàn.
 * INPUT: fileName (string). OUTPUT: string.
 */
export function sanitizeImportFileName(fileName) {
  return String(fileName || 'note.md')
    .normalize('NFD')
    .replace(/[\u0300-\u036F]/g, '')
    .replace(/đ/g, 'd')
    .replace(/Đ/g, 'd')
    .replace(/[^\w.-]+/g, '-')
    .replace(/^-+|-+$/g, '')
    || 'note.md'
}

/**
 * CHỨC NĂNG: Chuyển map `files_json` từ API sang mảng item có `uid` ổn định.
 * INPUT: filesJson (Object|null). OUTPUT: Array<{ uid, path, content }>.
 */
export function filesMapToList(filesJson) {
  if (!filesJson || typeof filesJson !== 'object' || Array.isArray(filesJson))
    return []

  return Object.entries(filesJson)
    .filter(([path, content]) => typeof path === 'string' && typeof content === 'string')
    .map(([path, content]) => ({
      uid: nextSkillFileUid(),
      path,
      content,
    }))
}

/**
 * CHỨC NĂNG: Đếm số file đính kèm trong `files_json`.
 * INPUT: filesJson (Object|null). OUTPUT: number.
 */
export function countSkillFiles(filesJson) {
  if (!filesJson || typeof filesJson !== 'object' || Array.isArray(filesJson))
    return 0

  return Object.keys(filesJson).length
}

/**
 * CHỨC NĂNG: Kiểm tra & chuyển mảng item UI thành payload `files_json` gửi API.
 * INPUT: list (Array<{ path, content }>).
 * OUTPUT: { payload: Object|null, error: string|null }.
 */
export function filesListToPayload(list) {
  const items = Array.isArray(list) ? list : []
  if (items.length === 0)
    return { payload: null, error: null }

  if (items.length > MAX_SKILL_FILES)
    return { payload: null, error: `Mỗi Skill chỉ được đính kèm tối đa ${MAX_SKILL_FILES} file tài liệu.` }

  const payload = {}
  const seenPaths = new Set()

  for (let i = 0; i < items.length; i += 1) {
    const rowNum = i + 1
    const path = String(items[i]?.path ?? '').trim()
    const content = String(items[i]?.content ?? '')

    if (!path)
      return { payload: null, error: `File đính kèm #${rowNum} chưa có đường dẫn (vd: references/guide.md).` }

    if (!isValidSkillFilePath(path)) {
      return {
        payload: null,
        error: `Đường dẫn "${path}" không hợp lệ (chỉ dùng chữ không dấu, số, ".", "_", "-", "/" và không chứa "..").`,
      }
    }

    if (seenPaths.has(path))
      return { payload: null, error: `Đường dẫn "${path}" bị trùng lặp.` }

    if (content.trim() === '')
      return { payload: null, error: `File "${path}" chưa có nội dung.` }

    if (getUtf8ByteLength(content) > MAX_SKILL_FILE_BYTES) {
      const maxKb = Math.round(MAX_SKILL_FILE_BYTES / 1024)

      return { payload: null, error: `File "${path}" vượt quá giới hạn ${maxKb} KB.` }
    }

    seenPaths.add(path)
    payload[path] = content
  }

  return { payload, error: null }
}
