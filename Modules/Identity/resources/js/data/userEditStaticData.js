/**
 * Dữ liệu tĩnh mẫu và bộ gộp dữ liệu động cho màn hình Chỉnh sửa người dùng (Identity).
 * Lưu giữ giá trị mặc định cho các trường chưa có dữ liệu từ API.
 */

export const USER_CENTER_TABS = [
  { value: 'general', title: 'Thông tin chung', icon: 'tabler-user' },
  { value: 'contact', title: 'Liên hệ', icon: 'tabler-address-book' },
  { value: 'account-settings', title: 'Cài đặt tài khoản', icon: 'tabler-settings' },
  { value: 'security', title: 'Bảo mật', icon: 'tabler-shield-lock' },
  { value: 'notes-tab', title: 'Ghi chú', icon: 'tabler-notes' },
]

export const USER_ACTIVITY_STATS = [
  {
    key: 'posts',
    label: 'Bài viết',
    value: '142',
    icon: 'tabler-file-text',
    color: 'primary',
  },
  {
    key: 'videos',
    label: 'Video',
    value: '36',
    icon: 'tabler-video',
    color: 'error',
  },
  {
    key: 'messages',
    label: 'Tin nhắn',
    value: '1.254',
    icon: 'tabler-message-circle',
    color: 'info',
  },
  {
    key: 'engagement',
    label: 'Tương tác',
    value: '98%',
    icon: 'tabler-bolt',
    color: 'success',
  },
]

export const USER_AVAILABLE_ROLES = [
  'Quản trị viên',
  'Content Creator',
  'Quản lý CSKH',
  'Biên tập viên',
]

export const DEFAULT_PERMISSION_GROUPS = [
  {
    key: 'content',
    title: 'Quản lý nội dung',
    description: 'Tạo, chỉnh sửa và xuất bản bài viết, chiến dịch truyền thông',
    enabled: true,
  },
  {
    key: 'ai-agent',
    title: 'Quản lý AI Agent',
    description: 'Cấu hình trợ lý AI, kịch bản phản hồi và prompt mẫu',
    enabled: true,
  },
  {
    key: 'omni-social',
    title: 'Quản lý kênh (Omni Social)',
    description: 'Kết nối và đồng bộ fanpage, tài khoản mạng xã hội',
    enabled: true,
  },
  {
    key: 'inbox',
    title: 'Quản lý inbox',
    description: 'Theo dõi, phân công và trả lời hội thoại khách hàng',
    enabled: false,
  },
  {
    key: 'system-admin',
    title: 'Quản trị hệ thống',
    description: 'Phân quyền nhân sự, cấu hình bảo mật và nhật ký hệ thống',
    enabled: false,
  },
]

export const DEFAULT_CONNECTED_SOCIALS = [
  {
    key: 'youtube',
    name: 'YouTube',
    handle: '@huethoima.official',
    icon: 'tabler-brand-youtube',
    color: 'error',
    connected: true,
  },
  {
    key: 'tiktok',
    name: 'TikTok',
    handle: '@huethoima.vn',
    icon: 'tabler-brand-tiktok',
    color: 'secondary',
    connected: true,
  },
  {
    key: 'facebook',
    name: 'Facebook',
    handle: 'Chưa liên kết trang',
    icon: 'tabler-brand-facebook',
    color: 'info',
    connected: false,
  },
  {
    key: 'instagram',
    name: 'Instagram',
    handle: 'Chưa liên kết tài khoản',
    icon: 'tabler-brand-instagram',
    color: 'warning',
    connected: false,
  },
]

/**
 * Định dạng chuỗi thời gian ISO từ API sang `dd/mm/yyyy HH:mm` (trả fallback nếu rỗng).
 */
export function formatUserDateTime(isoString, fallback = '') {
  if (!isoString)
    return fallback

  const parsed = new Date(isoString)
  if (Number.isNaN(parsed.getTime()))
    return fallback

  const day = String(parsed.getDate()).padStart(2, '0')
  const month = String(parsed.getMonth() + 1).padStart(2, '0')
  const year = parsed.getFullYear()
  const hours = String(parsed.getHours()).padStart(2, '0')
  const minutes = String(parsed.getMinutes()).padStart(2, '0')

  return `${day}/${month}/${year} ${hours}:${minutes}`
}

/**
 * Khởi tạo bản sao dữ liệu tĩnh mặc định cho màn hình Chỉnh sửa người dùng.
 */
export function createStaticUserEditState() {
  return {
    accountId: '#USR-1024',
    avatar: 'https://images.unsplash.com/photo-1544005313-94ddf0286df2?w=300',
    isVerified: true,
    createdAt: '10/06/2026 09:14',
    updatedAt: '12/12/2026 14:22',
    general: {
      fullName: 'Huệ thôi mà',
      nickname: 'huethoima',
      email: 'huethoima@gmail.com',
      phone: '0912 345 678',
      isActive: true,
    },
    contactDetails: {
      address: 'Tầng 8, Tòa nhà Innovation, Quận Cầu Giấy',
      city: 'Hà Nội',
      workSocial: '@huethoima_work (Zalo / Telegram)',
    },
    accountPrefs: {
      notifyEmailOnComment: true,
      autoAssignInbox: false,
    },
    security: {
      newPassword: '',
      confirmPassword: '',
      twoFactorEnabled: true,
    },
    adminNotesHistory: '10/06/2026: Khởi tạo tài khoản và cấp quyền Content Creator.\n15/09/2026: Bổ sung quyền quản lý kênh Omni Social.',
    selectedRoles: ['Content Creator', 'Biên tập viên'],
    permissionGroups: DEFAULT_PERMISSION_GROUPS.map(item => ({ ...item })),
    connectedSocials: DEFAULT_CONNECTED_SOCIALS.map(item => ({ ...item })),
    internalNote: 'Nhân sự phụ trách sản xuất video ngắn và quản lý lịch đăng tải hằng tuần cho nhóm thương hiệu.',
  }
}

/**
 * Gộp dữ liệu động trả về từ Identity API với dữ liệu tĩnh mặc định:
 * trường nào API có dữ liệu thì đổ vào, không có thì giữ nguyên giá trị tĩnh.
 */
export function mergeUserWithStaticDefaults(apiUser) {
  const base = createStaticUserEditState()
  if (!apiUser || typeof apiUser !== 'object')
    return base

  const hasVerifiedField = Object.hasOwn(apiUser, 'email_verified_at')
  const hasIsActiveSnake = typeof apiUser.is_active === 'boolean'
  const hasIsActiveCamel = typeof apiUser.isActive === 'boolean'

  const resolvedActive = hasIsActiveSnake
    ? apiUser.is_active
    : (hasIsActiveCamel ? apiUser.isActive : base.general.isActive)

  return {
    ...base,
    accountId: apiUser.id ? `#USR-${apiUser.id}` : base.accountId,
    avatar: apiUser.avatar || base.avatar,
    isVerified: hasVerifiedField ? Boolean(apiUser.email_verified_at) : base.isVerified,
    createdAt: formatUserDateTime(apiUser.created_at, base.createdAt),
    updatedAt: formatUserDateTime(apiUser.updated_at, base.updatedAt),
    general: {
      ...base.general,
      fullName: apiUser.fullName || apiUser.name || base.general.fullName,
      nickname: apiUser.nickname || base.general.nickname,
      email: apiUser.email || base.general.email,
      phone: apiUser.phone || base.general.phone,
      isActive: resolvedActive,
    },
    selectedRoles: Array.isArray(apiUser.roles) ? [...apiUser.roles] : base.selectedRoles,
  }
}
