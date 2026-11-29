<!--
  =====================================================================
  CHỨC NĂNG FILE: Card kết quả Thông tin văn phong (Writing Profile) 7 tabs.
  =====================================================================

  Hiển thị kết quả phân tích DNA văn phong mẫu tĩnh chuẩn Vuexy gồm 7 tab:
  1. Tổng quan (Chân dung nhân vật, Biểu đồ Radar DNA dùng CSS variables,
     Chỉ số phong cách, Thông số ngôn ngữ, Từ khóa nổi bật, Ví dụ minh họa
     văn phong 5 bộ lọc và Gợi ý ứng dụng).
  2. Giọng điệu (Tone Breakdown).
  3. Từ vựng (Signature Phrases & Trường từ vựng đời sống).
  4. Cấu trúc (Công thức 3 nhịp).
  5. Cảm xúc (Phổ cảm xúc Sentiment Spectrum).
  6. Đặc trưng (DNA Guardrails).
  7. Ứng dụng (Kịch bản theo nền tảng).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - currentExampleQuote(): Trả về trích dẫn mẫu tương ứng chip đang chọn.
  - addKeyword(): Thêm từ khóa tĩnh mới vào danh sách `topKeywords`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Không bắt buộc prop; sử dụng bộ dữ liệu mẫu tĩnh "Huệ thôi mà".
  - OUTPUT: Render Card kết quả Writing Profile 7 tab chuẩn Vuexy.
  =====================================================================
-->
<script setup>
import personaAvatar from '@images/avatars/avatar-2.png'
import { useSnackbar } from '@/composables/useSnackbar'

const snackbar = useSnackbar()

const activeProfileTab = ref('overview')
const activeExampleId = ref('featured')

const profileTabs = [
  { value: 'overview', label: 'Tổng quan', icon: 'tabler-file-text' },
  { value: 'tone', label: 'Giọng điệu', icon: 'tabler-speakerphone' },
  { value: 'vocabulary', label: 'Từ vựng', icon: 'tabler-vocabulary' },
  { value: 'structure', label: 'Cấu trúc', icon: 'tabler-triangle' },
  { value: 'emotion', label: 'Cảm xúc', icon: 'tabler-mood-smile' },
  { value: 'traits', label: 'Đặc trưng', icon: 'tabler-target' },
  { value: 'applications', label: 'Ứng dụng', icon: 'tabler-world' },
]

const personaTraits = ['Gần gũi', 'Hài hước', 'Tích cực', 'Đời thường', 'Truyền cảm hứng']

const styleIndexBars = [
  { label: 'Thân thiện / Gần gũi', percent: 95, color: 'primary', icon: 'tabler-heart' },
  { label: 'Hài hước / Duyên dáng', percent: 92, color: 'info', icon: 'tabler-mood-smile' },
  { label: 'Truyền cảm hứng', percent: 88, color: 'success', icon: 'tabler-sparkles' },
  { label: 'Đời thường / Chân thật', percent: 86, color: 'warning', icon: 'tabler-home' },
  { label: 'Thuyết phục / Kêu gọi', percent: 85, color: 'secondary', icon: 'tabler-speakerphone' },
]

const linguisticMetrics = [
  { label: 'Độ dài câu trung bình', value: '14.8 từ', icon: 'tabler-letter-case' },
  { label: 'Đoạn văn trung bình', value: '3.2 câu', icon: 'tabler-align-left' },
  { label: 'Tỷ lệ câu hỏi', value: '6.4%', icon: 'tabler-help-circle' },
  { label: 'Tỷ lệ câu cảm thán', value: '4.1%', icon: 'tabler-exclamation-mark' },
  { label: 'Mật độ từ mạnh', value: '3.8%', icon: 'tabler-bolt' },
]

const topKeywords = ref([
  'vợ chồng',
  'công việc',
  'kiếm tiền',
  'đời thường',
  'tận hưởng',
  'cân bằng',
  'xưởng in',
  'quán ăn',
  'cuộc sống',
  'thôi mà',
])

const EXTRA_KEYWORD_POOL = ['năng lượng', 'chân thật', 'tích cực', 'vui nha']

const exampleSamples = [
  {
    id: 'featured',
    label: 'Đoạn tiêu biểu',
    prefix: 'Hôm nay lại là một ngày vừa chạy xưởng, vừa lo quán, nhưng mà vui nha! 7 phần phấn đấu, 3 phần tận hưởng – đúng tinh thần ',
    highlight: 'thôi mà!',
  },
  {
    id: 'short',
    label: 'Câu ngắn',
    prefix: 'Sáng mở mắt thấy đơn hàng nổ ting ting, tự nhiên hết buồn ngủ ngang ',
    highlight: 'thôi mà!',
  },
  {
    id: 'long',
    label: 'Câu dài',
    prefix: 'Có những hôm hai vợ chồng xoay như chong chóng từ xưởng in ra tới quán ăn, mệt thì có mệt thật nhưng tối về ngồi ăn bữa cơm nóng là thấy mọi cố gắng đều xứng đáng ',
    highlight: 'thôi mà!',
  },
  {
    id: 'intro',
    label: 'Mở bài',
    prefix: 'Chào cả nhà, lại là một ngày bình thường nhưng không hề tầm thường của ',
    highlight: 'Huệ thôi mà!',
  },
  {
    id: 'outro',
    label: 'Kết bài',
    prefix: 'Làm hết sức, chơi hết mình, chuyện gì khó quá thì mình cười xòa một cái rồi tính tiếp ',
    highlight: 'thôi mà!',
  },
]

const applicationTips = [
  'Dùng làm DNA cho AI Writer (viết blog, kịch bản, status).',
  'Tạo nhiều biến thể: ngắn (status), trung (blog), dài (bài chuyên sâu).',
  'Giữ giọng điệu tự nhiên, hài hước; ưu tiên trải nghiệm thật và cảm xúc.',
  'Kết hợp tốt cho nội dung: vlog, review, kinh doanh, đời sống gia đình.',
]

const signaturePhrases = [
  'thôi mà!',
  '7 phần phấn đấu, 3 phần tận hưởng',
  'vừa chạy xưởng vừa lo quán',
  'nhưng mà vui nha',
]

const toneBreakdown = [
  { title: 'Hài hước tự nhiên (Situational Humor)', score: 92, desc: 'Kể chuyện cực nhọc bằng lăng kính lạc quan, biến áp lực công việc thành niềm vui nhẹ nhàng.' },
  { title: 'Gần gũi như tâm sự bạn bè', score: 95, desc: 'Không dùng từ ngữ hoa mỹ sáo rỗng, ưu tiên khẩu ngữ đời thường dễ chạm cảm xúc.' },
  { title: 'Truyền động lực thực tế', score: 88, desc: 'Khích lệ tinh thần chăm chỉ lao động nhưng vẫn biết yêu thương và thưởng cho bản thân.' },
  { title: 'Chân thật & Minh bạch', score: 90, desc: 'Chia sẻ cả niềm vui lẫn những tình huống dở khóc dở cười khi vận hành xưởng và quán.' },
]

const structureSteps = [
  { name: 'Nhịp 1 — Mở đầu bằng bối cảnh thực tế (Hook đời thường)', detail: 'Bắt đầu ngay bằng một tình huống đang diễn ra tại xưởng in, quán ăn hoặc sinh hoạt gia đình.' },
  { name: 'Nhịp 2 — Diễn biến hài hước & Bài học nhỏ', detail: 'Kể lại chi tiết thú vị trong ngày, lồng ghép góc nhìn tích cực và sự đồng hành của vợ chồng.' },
  { name: 'Nhịp 3 — Chốt hạ bằng triết lý “7 phần phấn đấu – 3 phần tận hưởng”', detail: 'Kết thúc bằng một câu ngắn gọn, sảng khoái kèm cụm từ nhận diện “thôi mà!”.' },
]

const emotionBars = [
  { name: 'Vui vẻ & Lạc quan (Joy & Optimism)', pct: 94, color: 'primary' },
  { name: 'Ấm áp & Gắn kết gia đình (Warmth)', pct: 90, color: 'error' },
  { name: 'Nhiệt huyết & Chăm chỉ (Determination)', pct: 88, color: 'success' },
  { name: 'Thư giãn & Tận hưởng (Relaxation)', pct: 84, color: 'info' },
]

const dnaTraitsRules = [
  'Luôn giữ tinh thần cân bằng: 7 phần phấn đấu công việc – 3 phần tận hưởng cuộc sống.',
  'Tránh giọng văn dạy đời, giáo điều; chỉ chia sẻ trải nghiệm thật của bản thân.',
  'Ưu tiên câu ngắn, nhịp nhanh, có điểm nhấn hài hước ở cuối đoạn.',
  'Lồng ghép tự nhiên cụm từ nhận diện “thôi mà!” ở vị trí đắt giá.',
]

const platformApps = [
  { platform: 'Facebook Cá nhân / Fanpage', icon: 'tabler-brand-facebook', color: 'primary', format: 'Status kể chuyện ngắn 80–150 từ kèm ảnh chụp thực tế tại xưởng hoặc quán.' },
  { platform: 'TikTok / YouTube Shorts', icon: 'tabler-brand-tiktok', color: 'secondary', format: 'Kịch bản Vlog 45–60s giọng đọc lồng tiếng (Voiceover) hài hước, nhịp nhanh.' },
  { platform: 'Blog Chia sẻ Kinh nghiệm', icon: 'tabler-article', color: 'info', format: 'Bài viết 800–1200 từ chia sẻ hành trình khởi nghiệp, cân bằng cuộc sống vợ chồng.' },
  { platform: 'Threads / Instagram', icon: 'tabler-brand-instagram', color: 'error', format: 'Caption ngắn 2–3 câu bắt trend, truyền năng lượng tích cực mỗi sáng.' },
]

/*
 * CHỨC NĂNG: Trả về trích dẫn ví dụ đang được chọn theo chip bộ lọc.
 * INPUT: activeExampleId.value.
 * OUTPUT: Object ví dụ { id, label, prefix, highlight }.
 */
const currentExampleQuote = computed(() => {
  return exampleSamples.find(item => item.id === activeExampleId.value) || exampleSamples[0]
})

/*
 * CHỨC NĂNG: Thêm 1 từ khóa mẫu tiếp theo vào danh sách từ khóa nổi bật (tĩnh).
 * INPUT: không có tham số.
 * OUTPUT: void.
 */
function addKeyword() {
  const nextWord = EXTRA_KEYWORD_POOL.find(word => !topKeywords.value.includes(word))
  if (!nextWord)
    return snackbar.info('Đã thêm đủ bộ từ khóa gợi ý mẫu.')

  topKeywords.value.push(nextWord)
  snackbar.success(`Đã thêm từ khóa "${nextWord}" vào danh sách xem trước.`)
}
</script>

<template>
  <VCard class="h-100">
    <VCardItem>
      <template #prepend>
        <VAvatar
          color="primary"
          variant="tonal"
          rounded
          size="38"
        >
          <VIcon
            icon="tabler-book"
            size="20"
          />
        </VAvatar>
      </template>

      <VCardTitle class="text-subtitle-1 font-weight-medium">
        Thông tin văn phong (Writing Profile)
      </VCardTitle>
      <VCardSubtitle class="text-body-2">
        Kết quả phân tích chi tiết DNA văn phong, sẵn sàng lưu và sử dụng cho AI Writer.
      </VCardSubtitle>
    </VCardItem>

    <VCardText>
      <!-- Thanh 7 Tabs ngang chuẩn Vuexy -->
      <VTabs
        v-model="activeProfileTab"
        show-arrows
      >
        <VTab
          v-for="tab in profileTabs"
          :key="tab.value"
          :value="tab.value"
        >
          <VIcon
            :icon="tab.icon"
            size="18"
            class="me-2"
          />
          {{ tab.label }}
        </VTab>
      </VTabs>

      <VDivider class="my-4" />

      <VWindow v-model="activeProfileTab">
        <!-- TAB 1: TỔNG QUAN -->
        <VWindowItem value="overview">
          <!-- Hàng 1: Chân dung văn phong & Biểu đồ Radar DNA -->
          <VRow class="mb-4">
            <VCol
              cols="12"
              md="6"
            >
              <div class="border rounded pa-4 h-100 d-flex flex-column justify-space-between">
                <div>
                  <div class="d-flex align-center mb-3">
                    <VIcon
                      icon="tabler-user"
                      color="primary"
                      size="18"
                      class="me-2"
                    />
                    <span class="text-body-1 font-weight-medium">
                      Chân dung văn phong
                    </span>
                  </div>

                  <div class="d-flex align-start gap-3 mb-4">
                    <VAvatar
                      size="76"
                      rounded
                      class="flex-shrink-0"
                    >
                      <VImg
                        :src="personaAvatar"
                        alt="Huệ thôi mà"
                        cover
                      />
                    </VAvatar>

                    <div class="flex-grow-1">
                      <div class="d-flex align-center flex-wrap gap-2 mb-1">
                        <span class="text-subtitle-1 font-weight-medium">
                          Huệ thôi mà
                        </span>
                        <VChip
                          size="x-small"
                          color="primary"
                          variant="tonal"
                        >
                          Personal Brand
                        </VChip>
                      </div>

                      <p class="text-body-2 text-medium-emphasis mb-0">
                        Vlog cá nhân, đời thường, hài hước và tích cực; chia sẻ công việc – cuộc sống theo tinh thần
                        <span class="font-weight-medium text-high-emphasis">“7 phần phấn đấu – 3 phần tận hưởng”</span>.
                      </p>
                    </div>
                  </div>
                </div>

                <div class="d-flex flex-wrap gap-2">
                  <VChip
                    v-for="trait in personaTraits"
                    :key="trait"
                    size="x-small"
                    color="primary"
                    variant="tonal"
                  >
                    {{ trait }}
                  </VChip>
                </div>
              </div>
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <div class="border rounded pa-4 h-100">
                <div class="d-flex align-center mb-2">
                  <VIcon
                    icon="tabler-dna"
                    color="primary"
                    size="18"
                    class="me-2"
                  />
                  <span class="text-body-1 font-weight-medium">
                    DNA văn phong
                  </span>
                  <span class="text-caption text-medium-emphasis ms-1">
                    (điểm tổng hợp)
                  </span>
                </div>

                <!-- Biểu đồ Radar Lục Giác dùng 100% biến theme Vuexy -->
                <div class="d-flex justify-center align-center">
                  <svg
                    viewBox="0 0 320 232"
                    class="radar-svg"
                  >
                    <polygon
                      points="160,42 225,79.5 225,154.5 160,192 95,154.5 95,79.5"
                      class="radar-ring-outer"
                    />
                    <polygon
                      points="160,67 203,92 203,142 160,167 117,142 117,92"
                      class="radar-ring-inner"
                    />
                    <polygon
                      points="160,92 182,104.5 182,129.5 160,142 138,129.5 138,104.5"
                      class="radar-ring-inner"
                    />

                    <line
                      x1="160"
                      y1="117"
                      x2="160"
                      y2="42"
                      class="radar-axis"
                    />
                    <line
                      x1="160"
                      y1="117"
                      x2="225"
                      y2="79.5"
                      class="radar-axis"
                    />
                    <line
                      x1="160"
                      y1="117"
                      x2="225"
                      y2="154.5"
                      class="radar-axis"
                    />
                    <line
                      x1="160"
                      y1="117"
                      x2="160"
                      y2="192"
                      class="radar-axis"
                    />
                    <line
                      x1="160"
                      y1="117"
                      x2="95"
                      y2="154.5"
                      class="radar-axis"
                    />
                    <line
                      x1="160"
                      y1="117"
                      x2="95"
                      y2="79.5"
                      class="radar-axis"
                    />

                    <polygon
                      points="160,45.7 219.7,82.5 217.1,150 160,184.5 104.8,148.9 98.9,81.8"
                      class="radar-area"
                    />

                    <circle
                      cx="160"
                      cy="45.7"
                      r="3.5"
                      class="radar-dot"
                    />
                    <circle
                      cx="219.7"
                      cy="82.5"
                      r="3.5"
                      class="radar-dot"
                    />
                    <circle
                      cx="217.1"
                      cy="150"
                      r="3.5"
                      class="radar-dot"
                    />
                    <circle
                      cx="160"
                      cy="184.5"
                      r="3.5"
                      class="radar-dot"
                    />
                    <circle
                      cx="104.8"
                      cy="148.9"
                      r="3.5"
                      class="radar-dot"
                    />
                    <circle
                      cx="98.9"
                      cy="81.8"
                      r="3.5"
                      class="radar-dot"
                    />

                    <text
                      x="160"
                      y="20"
                      text-anchor="middle"
                      class="text-caption radar-label"
                    >Thân thiện</text>
                    <text
                      x="160"
                      y="34"
                      text-anchor="middle"
                      class="text-caption font-weight-medium radar-value"
                    >95%</text>

                    <text
                      x="234"
                      y="74"
                      text-anchor="start"
                      class="text-caption radar-label"
                    >Hài hước</text>
                    <text
                      x="234"
                      y="88"
                      text-anchor="start"
                      class="text-caption font-weight-medium radar-value"
                    >92%</text>

                    <text
                      x="234"
                      y="152"
                      text-anchor="start"
                      class="text-caption radar-label"
                    >Cảm xúc</text>
                    <text
                      x="234"
                      y="166"
                      text-anchor="start"
                      class="text-caption font-weight-medium radar-value"
                    >88%</text>

                    <text
                      x="160"
                      y="209"
                      text-anchor="middle"
                      class="text-caption radar-label"
                    >Cấu trúc</text>
                    <text
                      x="160"
                      y="223"
                      text-anchor="middle"
                      class="text-caption font-weight-medium radar-value"
                    >90%</text>

                    <text
                      x="86"
                      y="152"
                      text-anchor="end"
                      class="text-caption radar-label"
                    >Thuyết phục</text>
                    <text
                      x="86"
                      y="166"
                      text-anchor="end"
                      class="text-caption font-weight-medium radar-value"
                    >85%</text>

                    <text
                      x="86"
                      y="74"
                      text-anchor="end"
                      class="text-caption radar-label"
                    >Gần gũi</text>
                    <text
                      x="86"
                      y="88"
                      text-anchor="end"
                      class="text-caption font-weight-medium radar-value"
                    >94%</text>
                  </svg>
                </div>
              </div>
            </VCol>
          </VRow>

          <!-- Hàng 2: 3 cột (Chỉ số phong cách | Thông số tổng quan | Từ khóa nổi bật) -->
          <VRow class="mb-4">
            <VCol
              cols="12"
              md="4"
            >
              <div class="border rounded pa-4 h-100">
                <div class="d-flex align-center mb-3">
                  <VIcon
                    icon="tabler-adjustments"
                    color="primary"
                    size="18"
                    class="me-2"
                  />
                  <span class="text-body-2 font-weight-medium">
                    Chỉ số phong cách
                  </span>
                </div>

                <div class="d-flex flex-column gap-3">
                  <div
                    v-for="bar in styleIndexBars"
                    :key="bar.label"
                  >
                    <div class="d-flex align-center justify-space-between text-caption mb-1">
                      <span class="d-inline-flex align-center text-truncate me-2">
                        <VIcon
                          :icon="bar.icon"
                          :color="bar.color"
                          size="14"
                          class="me-1 flex-shrink-0"
                        />
                        <span class="text-truncate">{{ bar.label }}</span>
                      </span>
                      <span class="font-weight-medium">{{ bar.percent }}%</span>
                    </div>
                    <VProgressLinear
                      :model-value="bar.percent"
                      :color="bar.color"
                      height="5"
                      rounded
                    />
                  </div>
                </div>
              </div>
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <div class="border rounded pa-4 h-100">
                <div class="d-flex align-center mb-3">
                  <VIcon
                    icon="tabler-chart-bar"
                    color="primary"
                    size="18"
                    class="me-2"
                  />
                  <span class="text-body-2 font-weight-medium">
                    Thông số tổng quan
                  </span>
                </div>

                <div class="d-flex flex-column gap-3">
                  <div
                    v-for="metric in linguisticMetrics"
                    :key="metric.label"
                    class="d-flex align-center justify-space-between text-caption"
                  >
                    <span class="d-inline-flex align-center text-medium-emphasis text-truncate me-2">
                      <VIcon
                        :icon="metric.icon"
                        color="primary"
                        size="15"
                        class="me-2 flex-shrink-0"
                      />
                      <span class="text-truncate">{{ metric.label }}</span>
                    </span>
                    <span class="font-weight-medium text-no-wrap">
                      {{ metric.value }}
                    </span>
                  </div>
                </div>
              </div>
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <div class="border rounded pa-4 h-100">
                <div class="d-flex align-center mb-3">
                  <VIcon
                    icon="tabler-hash"
                    color="primary"
                    size="18"
                    class="me-2"
                  />
                  <span class="text-body-2 font-weight-medium">
                    Từ khóa nổi bật
                  </span>
                </div>

                <div class="d-flex flex-wrap gap-2">
                  <VChip
                    v-for="kw in topKeywords"
                    :key="kw"
                    size="x-small"
                    color="primary"
                    variant="tonal"
                  >
                    {{ kw }}
                  </VChip>

                  <VChip
                    size="x-small"
                    variant="tonal"
                    color="secondary"
                    prepend-icon="tabler-plus"
                    class="cursor-pointer"
                    @click="addKeyword"
                  >
                    Thêm
                  </VChip>
                </div>
              </div>
            </VCol>
          </VRow>

          <!-- Hàng 3: Ví dụ minh họa văn phong & Gợi ý ứng dụng -->
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <div class="border rounded pa-4 h-100 d-flex flex-column justify-space-between">
                <div>
                  <div class="d-flex align-center mb-3">
                    <VIcon
                      icon="tabler-quote"
                      color="primary"
                      size="18"
                      class="me-2"
                    />
                    <span class="text-body-2 font-weight-medium">
                      Ví dụ minh họa văn phong
                    </span>
                  </div>

                  <div class="d-flex flex-wrap gap-2 mb-4">
                    <VChip
                      v-for="ex in exampleSamples"
                      :key="ex.id"
                      size="x-small"
                      :color="activeExampleId === ex.id ? 'primary' : 'secondary'"
                      :variant="activeExampleId === ex.id ? 'flat' : 'tonal'"
                      class="cursor-pointer"
                      @click="activeExampleId = ex.id"
                    >
                      {{ ex.label }}
                    </VChip>
                  </div>
                </div>

                <div class="quote-highlight-box rounded pa-3">
                  <div class="d-flex align-start gap-2">
                    <VIcon
                      icon="tabler-quote"
                      color="primary"
                      size="18"
                      class="flex-shrink-0"
                    />
                    <p class="text-body-2 mb-0">
                      “{{ currentExampleQuote.prefix }}
                      <span class="text-primary font-weight-medium">{{ currentExampleQuote.highlight }}</span>”
                    </p>
                  </div>
                </div>
              </div>
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <div class="border rounded pa-4 h-100">
                <div class="d-flex align-center mb-3">
                  <VIcon
                    icon="tabler-bulb"
                    color="primary"
                    size="18"
                    class="me-2"
                  />
                  <span class="text-body-2 font-weight-medium">
                    Gợi ý ứng dụng
                  </span>
                </div>

                <div class="d-flex flex-column gap-3">
                  <div
                    v-for="(tip, idx) in applicationTips"
                    :key="idx"
                    class="d-flex align-start text-body-2"
                  >
                    <VIcon
                      icon="tabler-circle-check"
                      color="success"
                      size="18"
                      class="me-2 flex-shrink-0"
                    />
                    <span>{{ tip }}</span>
                  </div>
                </div>
              </div>
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- TAB 2: GIỌNG ĐIỆU -->
        <VWindowItem value="tone">
          <div class="text-subtitle-1 font-weight-medium mb-1">
            Phân tích Sắc thái Giọng điệu (Tone Profile)
          </div>
          <div class="text-body-2 text-medium-emphasis mb-4">
            Sự hòa quyện giữa nét dí dỏm đời thường và năng lượng tích cực của người làm kinh doanh trẻ.
          </div>

          <VRow>
            <VCol
              v-for="item in toneBreakdown"
              :key="item.title"
              cols="12"
              sm="6"
            >
              <div class="border rounded pa-4 h-100">
                <div class="d-flex justify-space-between align-center gap-2 mb-2">
                  <span class="text-body-2 font-weight-medium">
                    {{ item.title }}
                  </span>
                  <VChip
                    size="x-small"
                    color="primary"
                    variant="flat"
                  >
                    {{ item.score }}%
                  </VChip>
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ item.desc }}
                </div>
              </div>
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- TAB 3: TỪ VỰNG -->
        <VWindowItem value="vocabulary">
          <div class="text-subtitle-1 font-weight-medium mb-4">
            Hệ thống Từ vựng Đặc trưng &amp; Cụm từ Cửa miệng
          </div>

          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <div class="border rounded pa-4 h-100">
                <div class="text-body-2 font-weight-medium text-primary mb-3">
                  Cụm từ nhận diện thương hiệu cá nhân (Signature Phrases)
                </div>
                <div class="d-flex flex-wrap gap-2">
                  <VChip
                    v-for="phrase in signaturePhrases"
                    :key="phrase"
                    size="small"
                    color="primary"
                    variant="tonal"
                  >
                    {{ phrase }}
                  </VChip>
                </div>
              </div>
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <div class="border rounded pa-4 h-100">
                <div class="text-body-2 font-weight-medium mb-2">
                  Trường từ vựng bối cảnh đời sống
                </div>
                <div class="text-body-2 text-medium-emphasis mb-2">
                  <span class="font-weight-medium text-high-emphasis">Công việc:</span> xưởng in, đơn hàng, khách quen, máy chạy, quán ăn.
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  <span class="font-weight-medium text-high-emphasis">Gia đình &amp; Cảm xúc:</span> vợ chồng, bữa cơm nhà, chill cuối tuần, năng lượng tích cực.
                </div>
              </div>
            </VCol>
          </VRow>
        </VWindowItem>

        <!-- TAB 4: CẤU TRÚC -->
        <VWindowItem value="structure">
          <div class="text-subtitle-1 font-weight-medium mb-4">
            Công thức Triển khai Bài viết 3 Nhịp
          </div>

          <div class="d-flex flex-column gap-3">
            <div
              v-for="(step, idx) in structureSteps"
              :key="step.name"
              class="border rounded pa-4"
            >
              <div class="d-flex align-center gap-2 mb-2">
                <VAvatar
                  color="primary"
                  size="24"
                  variant="tonal"
                >
                  <span class="text-caption font-weight-medium">{{ idx + 1 }}</span>
                </VAvatar>
                <span class="text-body-2 font-weight-medium">
                  {{ step.name }}
                </span>
              </div>
              <div class="text-body-2 text-medium-emphasis">
                {{ step.detail }}
              </div>
            </div>
          </div>
        </VWindowItem>

        <!-- TAB 5: CẢM XÚC -->
        <VWindowItem value="emotion">
          <div class="text-subtitle-1 font-weight-medium mb-4">
            Phổ Cảm Xúc Trong Nội Dung (Sentiment Spectrum)
          </div>

          <div class="d-flex flex-column gap-3">
            <div
              v-for="em in emotionBars"
              :key="em.name"
              class="border rounded pa-4"
            >
              <div class="d-flex justify-space-between text-body-2 font-weight-medium mb-2">
                <span>{{ em.name }}</span>
                <span :class="`text-${em.color}`">{{ em.pct }}%</span>
              </div>
              <VProgressLinear
                :model-value="em.pct"
                :color="em.color"
                height="6"
                rounded
              />
            </div>
          </div>
        </VWindowItem>

        <!-- TAB 6: ĐẶC TRƯNG -->
        <VWindowItem value="traits">
          <div class="text-subtitle-1 font-weight-medium mb-4">
            Quy tắc Viết Bắt Buộc (DNA Guardrails)
          </div>

          <div class="d-flex flex-column gap-3">
            <div
              v-for="rule in dnaTraitsRules"
              :key="rule"
              class="border rounded pa-4 d-flex align-center gap-3 text-body-2"
            >
              <VIcon
                icon="tabler-circle-check"
                color="primary"
                size="20"
                class="flex-shrink-0"
              />
              <span>{{ rule }}</span>
            </div>
          </div>
        </VWindowItem>

        <!-- TAB 7: ỨNG DỤNG -->
        <VWindowItem value="applications">
          <div class="text-subtitle-1 font-weight-medium mb-4">
            Kịch bản Áp dụng DNA “Huệ thôi mà” theo Nền tảng
          </div>

          <VRow>
            <VCol
              v-for="app in platformApps"
              :key="app.platform"
              cols="12"
              sm="6"
            >
              <div class="border rounded pa-4 h-100">
                <div class="d-flex align-center gap-2 mb-2">
                  <VAvatar
                    :color="app.color"
                    variant="tonal"
                    size="32"
                    rounded
                  >
                    <VIcon
                      :icon="app.icon"
                      size="18"
                    />
                  </VAvatar>
                  <span class="text-body-2 font-weight-medium">
                    {{ app.platform }}
                  </span>
                </div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ app.format }}
                </div>
              </div>
            </VCol>
          </VRow>
        </VWindowItem>
      </VWindow>
    </VCardText>
  </VCard>
</template>

<style scoped>
.radar-svg {
  inline-size: 100%;
  max-inline-size: 310px;
  overflow: visible;
}

.radar-ring-outer {
  fill: rgba(var(--v-theme-primary), 0.04);
  stroke: rgba(var(--v-border-color), var(--v-border-opacity));
  stroke-width: 1;
}

.radar-ring-inner,
.radar-axis {
  fill: none;
  stroke: rgba(var(--v-border-color), var(--v-border-opacity));
  stroke-width: 1;
}

.radar-area {
  fill: rgba(var(--v-theme-primary), 0.22);
  stroke: rgb(var(--v-theme-primary));
  stroke-width: 2;
}

.radar-dot {
  fill: rgb(var(--v-theme-primary));
}

.radar-label {
  fill: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity));
}

.radar-value {
  fill: rgb(var(--v-theme-primary));
}

.quote-highlight-box {
  background: rgba(var(--v-theme-primary), 0.08);
  border: 1px solid rgba(var(--v-theme-primary), 0.22);
}
</style>
