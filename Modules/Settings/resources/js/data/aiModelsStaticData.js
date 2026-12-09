/*
 * =====================================================================
 * CHỨC NĂNG FILE: Tập trung hằng số và dữ liệu mẫu tĩnh cho màn hình
 * Cài đặt AI & Mô hình (`AiModelsTab` và các tab con).
 * =====================================================================
 *
 * Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
 * - Tách toàn bộ mảng options cố định và dữ liệu demo tĩnh ra khỏi các file `.vue`.
 * - Các dữ liệu có thể chỉnh sửa trên UI được trả qua factory function (`createDefault*`)
 *   để tránh rò rỉ tham chiếu giữa các lần mount component.
 *
 * CÁC HẰNG SỐ & HÀM EXPORT TRONG FILE:
 * - AI_MODELS_HORIZONTAL_TABS, AI_PROVIDER_PRESETS, AI_LANGUAGE_OPTIONS,
 *   AI_OVERVIEW_KPIS, AI_QUICK_TOOLS, AI_WRITING_VOICES.
 * - createDefaultAiLimits, createDefaultProviderDetails, createDefaultModelCatalog,
 *   createDefaultPromptTemplates, createDefaultImagePresetConfig,
 *   createDefaultContentPipeline, createDefaultAdvancedAi.
 *
 * INPUT/OUTPUT CỦA MODULE (tổng thể):
 * - INPUT : không.
 * - OUTPUT: hằng số tĩnh & object khởi tạo trạng thái mặc định cho các tab AI Models.
 * =====================================================================
 */

export const AI_MODELS_HORIZONTAL_TABS = [
  { value: 'overview', label: 'Tổng quan', icon: 'tabler-dashboard' },
  { value: 'providers', label: 'Nhà cung cấp', icon: 'tabler-server' },
  { value: 'models', label: 'Mô hình AI', icon: 'tabler-cpu' },
  { value: 'prompts', label: 'Mẫu Prompt', icon: 'tabler-file-text' },
  { value: 'writing-styles', label: 'Phong cách viết', icon: 'tabler-pencil' },
  { value: 'image-styles', label: 'Phong cách hình ảnh', icon: 'tabler-photo' },
  { value: 'content-gen', label: 'Tạo nội dung', icon: 'tabler-wand' },
  { value: 'advanced', label: 'Cài đặt nâng cao', icon: 'tabler-adjustments' },
]

export const AI_PROVIDER_PRESETS = [
  { title: 'OpenAI', value: 'openai', driver: 'openai', endpoint: 'https://api.openai.com/v1' },

  // Anthropic: base_url là ORIGIN — driver tự nối 'v1/...' (không để /v1 ở đây kẻo /v1/v1).
  { title: 'Anthropic (Claude)', value: 'anthropic', driver: 'anthropic', endpoint: 'https://api.anthropic.com' },

  // Gemini: ORIGIN — driver tự nối 'v1beta/...'.
  { title: 'Google AI (Gemini)', value: 'gemini', driver: 'gemini', endpoint: 'https://generativelanguage.googleapis.com' },
  { title: 'OpenAI tương thích (Custom)', value: 'openai-compatible', driver: 'openai-compatible', endpoint: '' },
  { title: 'Anthropic tương thích (Custom)', value: 'anthropic-compatible', driver: 'anthropic-compatible', endpoint: '' },
  { title: 'ElevenLabs', value: 'elevenlabs', driver: 'elevenlabs', endpoint: 'https://api.elevenlabs.io/v1' },
  { title: 'XPIKI (ảnh/video)', value: 'xpiki', driver: 'xpiki', endpoint: 'https://api.xpiki.com/v1' },
]

export const AI_LANGUAGE_OPTIONS = [
  { value: 'vi', title: 'Tiếng Việt' },
  { value: 'en', title: 'English' },
  { value: 'ja', title: '日本語' },
]

export const AI_OVERVIEW_KPIS = [
  { title: 'Nhà cung cấp', value: '6', subtext: 'Đang kết nối', icon: 'tabler-server', color: 'primary' },
  { title: 'Mô hình AI', value: '18', subtext: 'Đang sử dụng', icon: 'tabler-cpu', color: 'primary' },
  { title: 'Lượt tạo nội dung', value: '1,256', trend: '+12.5%', trendColor: 'text-success', subtext: '7 ngày qua', icon: 'tabler-file-analytics', color: 'info' },
  { title: 'Chi phí ước tính', value: '$12.34', trend: '+8.2%', trendColor: 'text-error', subtext: 'Tháng này', icon: 'tabler-credit-card', color: 'error' },
]

export const AI_QUICK_TOOLS = [
  { title: 'Kiểm tra kết nối API', desc: 'Kiểm tra trạng thái các nhà cung cấp', icon: 'tabler-plug-connected', color: 'success', targetTab: 'providers' },
  { title: 'Xem nhật ký sử dụng', desc: 'Xem chi tiết lượt sử dụng và chi phí', icon: 'tabler-file-analytics', color: 'primary', targetTab: 'models' },
  { title: 'Quản lý mẫu Prompt', desc: 'Tạo, chỉnh sửa và quản lý mẫu', icon: 'tabler-file-text', color: 'primary', targetTab: 'prompts' },
  { title: 'Thư viện phong cách', desc: 'Quản lý phong cách viết và hình ảnh', icon: 'tabler-palette', color: 'error', targetTab: 'writing-styles' },
  { title: 'Xóa cache mô hình', desc: 'Xóa dữ liệu tạm, làm mới cấu hình', icon: 'tabler-refresh', color: 'warning', targetTab: 'advanced' },
]

export const AI_WRITING_VOICES = [
  { name: 'Thân thiện & Trẻ trung', desc: 'Gần gũi, bắt trend, dùng từ ngữ đời thường thu hút tương tác GenZ.', traits: ['Gần gũi', 'Bắt trend', 'Có Emoji'], icon: 'tabler-mood-smile', bg: 'primary', color: 'primary', isDefault: true },
  { name: 'Chuyên gia & Tin cậy', desc: 'Rõ ràng, mạch lạc, dẫn chứng số liệu thuyết phục khách hàng B2B.', traits: ['Chuyên sâu', 'Trang trọng', 'Số liệu'], icon: 'tabler-briefcase', bg: 'info', color: 'info', isDefault: false },
  { name: 'Bán hàng Trực diện (Direct Sales)', desc: 'Đi thẳng vào ưu đãi, đánh trúng tâm lý FOMO và thúc đẩy chốt đơn.', traits: ['Chốt đơn', 'FOMO', 'CTA mạnh'], icon: 'tabler-speakerphone', bg: 'success', color: 'success', isDefault: false },
]

/**
 * CHỨC NĂNG: Trả bản sao mặc định cho card Giới hạn & Kiểm soát (demo).
 * INPUT: không. OUTPUT: Object.
 */
export function createDefaultAiLimits() {
  return {
    dailyCostUsd: '10',
    rpm: '60',
    costControl: true,
    alert80: true,
    autoPause: false,
    detailedLogs: true,
  }
}

/**
 * CHỨC NĂNG: Trả bản sao danh sách nhà cung cấp demo cho Tab 2.
 * INPUT: không. OUTPUT: Array<Object>.
 */
export function createDefaultProviderDetails() {
  return [
    { name: 'OpenAI', latency: '320ms', modelsCount: 3, enabled: true, apiKey: 'sk-proj-98a7sdf987a98sdf798a7sdf', endpoint: 'https://api.openai.com/v1', monthlyCap: '50', showKey: false, icon: 'tabler-sparkles', bg: '#10a37f', color: 'white' },
    { name: 'Anthropic (Claude)', latency: '410ms', modelsCount: 2, enabled: true, apiKey: 'sk-ant-api03-876sdf876sdf876s', endpoint: 'https://api.anthropic.com/v1', monthlyCap: '40', showKey: false, icon: 'tabler-brain', bg: '#f3e5d8', color: '#18181b' },
    { name: 'Google AI (Gemini)', latency: '240ms', modelsCount: 4, enabled: true, apiKey: 'AIzaSyB9876sdf876sdf876sdf87', endpoint: 'https://generativelanguage.googleapis.com', monthlyCap: '30', showKey: false, icon: 'tabler-star-four-points', bg: '#eef2ff', color: '#4285F4' },
    { name: 'RunwayML Video', latency: '1,200ms', modelsCount: 3, enabled: true, apiKey: 'rw-live-987sdf987sdf987sdf', endpoint: 'https://api.runwayml.com/v1', monthlyCap: '80', showKey: false, icon: 'tabler-video', bg: '#18181b', color: 'white' },
  ]
}

/**
 * CHỨC NĂNG: Trả bản sao danh mục mô hình AI demo cho Tab 3.
 * INPUT: không. OUTPUT: Array<Object>.
 */
export function createDefaultModelCatalog() {
  return [
    { id: 1, name: 'GPT-4o', provider: 'OpenAI', type: 'Văn bản (LLM)', typeColor: 'primary', context: '128K tokens', cost: '$2.50 / 1M', speed: 'Rất nhanh', isDefault: true, active: true },
    { id: 2, name: 'Claude 3.5 Sonnet', provider: 'Anthropic', type: 'Văn bản (LLM)', typeColor: 'primary', context: '200K tokens', cost: '$3.00 / 1M', speed: 'Nhanh', isDefault: false, active: true },
    { id: 3, name: 'Gemini 1.5 Flash', provider: 'Google AI', type: 'Văn bản (LLM)', typeColor: 'primary', context: '1M tokens', cost: '$0.35 / 1M', speed: 'Siêu tốc', isDefault: false, active: true },
    { id: 4, name: 'DALL-E 3 HD', provider: 'OpenAI', type: 'Hình ảnh', typeColor: 'info', context: '1024x1024px', cost: '$0.04 / ảnh', speed: 'Trung bình', isDefault: true, active: true },
    { id: 5, name: 'Stable Diffusion XL', provider: 'Stability AI', type: 'Hình ảnh', typeColor: 'info', context: '1024x1024px', cost: '$0.01 / ảnh', speed: 'Nhanh', isDefault: false, active: false },
    { id: 6, name: 'Runway Gen-3 Alpha', provider: 'Runway', type: 'Video', typeColor: 'warning', context: '10s 1080p', cost: '$0.50 / video', speed: 'Chậm', isDefault: true, active: true },
  ]
}

/**
 * CHỨC NĂNG: Trả bản sao danh sách mẫu Prompt hệ thống demo cho Tab 4.
 * INPUT: không. OUTPUT: Array<Object>.
 */
export function createDefaultPromptTemplates() {
  return [
    { id: 1, category: 'Social Post', title: 'Bài đăng giới thiệu sản phẩm chuẩn chuyển đổi', uses: 342, template: 'Hãy đóng vai chuyên gia Content Marketing. Viết bài đăng cho {{platform}} giới thiệu sản phẩm {{product_name}} với giọng văn {{tone}}. Nhấn mạnh 3 lợi ích chính và kết thúc bằng CTA.', variables: ['{{platform}}', '{{product_name}}', '{{tone}}'] },
    { id: 2, category: 'Image Prompt', title: 'Tạo câu lệnh ảnh sản phẩm thương mại', uses: 218, template: 'A professional commercial product photography of {{subject}}, placed on {{surface}}, {{lighting}} lighting, shallow depth of field, 8k photorealistic.', variables: ['{{subject}}', '{{surface}}', '{{lighting}}'] },
  ]
}

/**
 * CHỨC NĂNG: Trả bản sao cấu hình phong cách hình ảnh demo cho Tab 6.
 * INPUT: không. OUTPUT: Object.
 */
export function createDefaultImagePresetConfig() {
  return {
    styleSuffix: 'photorealistic, 8k resolution, cinematic lighting, commercial photography, sharp focus, natural warm tones',
    negativePrompt: 'blurry, low quality, distorted hands, extra fingers, watermark, text, oversaturated, ugly',
    autoUpscale: true,
    autoWatermark: false,
    convertWebp: true,
  }
}

/**
 * CHỨC NĂNG: Trả bản sao cấu hình quy trình tạo nội dung demo cho Tab 7.
 * INPUT: không. OUTPUT: Object.
 */
export function createDefaultContentPipeline() {
  return {
    hashtagCount: '5 – 10 Hashtags',
    emojiLevel: 'Vừa phải (2–4 emoji/đoạn)',
    autoCta: true,
    policyCheck: true,
    autoTranslate: false,
  }
}

/**
 * CHỨC NĂNG: Trả bản sao cài đặt kỹ thuật nâng cao demo cho Tab 8.
 * INPUT: không. OUTPUT: Object.
 */
export function createDefaultAdvancedAi() {
  return {
    temperature: 0.7,
    fallbackModel: 'Claude 3.5 Sonnet (Anthropic)',
    webhookUrl: 'https://api.yourdomain.com/webhooks/ai-completed',
    semanticCache: true,
  }
}
