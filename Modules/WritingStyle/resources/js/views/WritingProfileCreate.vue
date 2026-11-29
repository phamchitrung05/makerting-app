<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện chính AI Agent phân tích văn phong (dữ liệu tĩnh).
  =====================================================================

  Chuẩn hóa hoàn chỉnh bố cục AI Agent phân tích văn phong theo ngôn ngữ
  thiết kế Vuexy (`VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`) bằng dữ liệu tĩnh:
  - Page Header chuẩn với 3 nút CTA (Xem Prompt, Lưu Writing Profile, Chạy Agent).
  - Hàng 4 thẻ KPI tổng quan (Agent đang chạy, Bước đã hoàn tất, Tỷ lệ thành
    công, Profile đã tạo).
  - Bố cục 2 cột chính:
    + Cột trái (`lg="5"`): Card Thiết lập Agent phân tích (Form 2x2 chuẩn
      AppTextField/AppSelect + 3 tab nguồn dữ liệu Dán nội dung / Từ URL / Từ File)
      và component `AgentLogCard`.
    + Cột phải (`lg="7"`): component `WritingProfileResultCard` (7 tabs DNA).
  - Hộp thoại xem nhanh System Prompt DNA chuẩn Vuexy kèm nút sao chép.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - computedWordCount(): Đếm số từ trong ô nhập nội dung mẫu.
  - triggerFileSelect() / handleFileSelect(): Chọn file cục bộ xem trước tên tệp.
  - runAgentWorkflow(): Mô phỏng chạy Agent và thông báo snackbar.
  - copySystemPrompt(): Sao chép System Prompt mẫu vào clipboard.
  - saveWritingProfile(): Thông báo lưu hồ sơ tĩnh qua snackbar.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Không nhận prop; vận hành hoàn toàn bằng dữ liệu tĩnh.
  - OUTPUT: Render trang tạo & phân tích Writing Profile chuẩn kiến trúc dự án.
  =====================================================================
-->
<script setup>
import { useSnackbar } from '@/composables/useSnackbar'
import AgentLogCard from '../components/AgentLogCard.vue'
import WritingProfileResultCard from '../components/WritingProfileResultCard.vue'

const snackbar = useSnackbar()

const isRunningAgent = ref(false)
const promptDialog = ref(false)
const inputSourceTab = ref('paste')
const fileInputRef = ref(null)
const selectedFileName = ref('')

const topKpis = [
  { label: 'Agent đang chạy', value: '3', trend: '↗ +2', icon: 'tabler-robot', color: 'primary' },
  { label: 'Bước đã hoàn tất', value: '18', trend: '↗ +6', icon: 'tabler-stack-2', color: 'info' },
  { label: 'Tỷ lệ thành công', value: '96%', trend: '↗ +4.2%', icon: 'tabler-target', color: 'success' },
  { label: 'Profile đã tạo', value: '12', trend: '↗ +3', icon: 'tabler-user', color: 'warning' },
]

const contentTypeOptions = [
  'Bài viết (Blog/Article)',
  'Status / Mạng xã hội',
  'Kịch bản Video / Vlog',
  'Email Marketing',
]

const objectiveOptions = [
  'Xác định DNA văn phong và tạo Writing Profile',
  'So sánh độ nhất quán thương hiệu',
  'Trích xuất từ khóa & cấu trúc câu',
]

const dataSourceOptions = [
  'Nội dung mẫu (dán/URL/File)',
  'Đồng bộ từ Fanpage / Blog',
  'Kho bài viết đã lưu',
]

const agentConfig = reactive({
  taskName: 'Phân tích văn phong thương hiệu',
  contentType: 'Bài viết (Blog/Article)',
  objective: 'Xác định DNA văn phong và tạo Writing Profile',
  dataSource: 'Nội dung mẫu (dán/URL/File)',
})

const sampleInputText = ref(
  'Hôm nay lại là một ngày vừa chạy xưởng, vừa lo quán, nhưng mà vui nha! 7 phần phấn đấu, 3 phần tận hưởng – đúng tinh thần thôi mà!',
)

const sampleUrl = ref('https://blog.huethoima.vn/mot-ngay-chay-xuong')

const agentLogs = ref([
  {
    time: '10:24:36',
    agent: 'Orchestrator',
    desc: 'Điều phối quy trình phân tích văn phong.',
    status: 'success',
    statusLabel: 'Thành công',
    statusColor: 'success',
    statusIcon: 'tabler-check',
    icon: 'tabler-robot',
    color: 'primary',
  },
  {
    time: '10:24:58',
    agent: 'Analyzer',
    desc: 'Trích xuất đặc trưng ngôn ngữ (từ vựng, câu, nhịp,...).',
    status: 'success',
    statusLabel: 'Thành công',
    statusColor: 'success',
    statusIcon: 'tabler-check',
    icon: 'tabler-network',
    color: 'info',
  },
  {
    time: '10:25:12',
    agent: 'URL Scraper',
    desc: 'Phát hiện 1 đoạn trích dẫn ngắn dưới 20 từ, giữ lại ngữ cảnh gốc.',
    status: 'warning',
    statusLabel: 'Cảnh báo',
    statusColor: 'warning',
    statusIcon: 'tabler-alert-triangle',
    icon: 'tabler-link',
    color: 'warning',
  },
  {
    time: '10:25:21',
    agent: 'Style Analyzer',
    desc: 'Xác định giọng điệu, cảm xúc và phong cách tổng thể.',
    status: 'success',
    statusLabel: 'Thành công',
    statusColor: 'success',
    statusIcon: 'tabler-check',
    icon: 'tabler-sparkles',
    color: 'primary',
  },
  {
    time: '10:25:47',
    agent: 'Profile Builder',
    desc: 'Tổng hợp DNA và tạo Writing Profile.',
    status: 'success',
    statusLabel: 'Thành công',
    statusColor: 'success',
    statusIcon: 'tabler-check',
    icon: 'tabler-edit',
    color: 'info',
  },
  {
    time: '10:26:02',
    agent: 'Summarizer',
    desc: 'Sinh báo cáo & gợi ý ứng dụng.',
    status: 'success',
    statusLabel: 'Thành công',
    statusColor: 'success',
    statusIcon: 'tabler-check',
    icon: 'tabler-file-check',
    color: 'success',
  },
  {
    time: '10:26:10',
    agent: 'Sync Webhook',
    desc: 'Bỏ qua đồng bộ bên ngoài (đang ở chế độ xem trước dữ liệu tĩnh).',
    status: 'error',
    statusLabel: 'Lỗi',
    statusColor: 'error',
    statusIcon: 'tabler-circle-x',
    icon: 'tabler-alert-circle',
    color: 'error',
  },
])

const SYSTEM_PROMPT_PREVIEW = [
  'ROLE: Bạn là "Huệ thôi mà" (Personal Brand) — người chia sẻ câu chuyện đời thường, công việc xưởng in, quán ăn và cuộc sống vợ chồng.',
  'SPIRIT: "7 phần phấn đấu – 3 phần tận hưởng".',
  'TONE: Thân thiện (95%), Gần gũi (94%), Hài hước duyên dáng (92%), Tích cực & Cảm xúc (88%).',
  'STYLE: Câu ngắn gọn (~14.8 từ/câu), tự nhiên như đang trò chuyện, kết câu bằng cụm từ đặc trưng "thôi mà!".',
].join('\n')

/*
 * CHỨC NĂNG: Tính số từ hiện có trong ô dán nội dung mẫu.
 * INPUT: sampleInputText.value.
 * OUTPUT: number tổng số từ.
 */
const computedWordCount = computed(() => {
  const trimmed = sampleInputText.value.trim()

  return trimmed ? trimmed.split(/\s+/).length : 0
})

/*
 * CHỨC NĂNG: Mở trình chọn tệp bài mẫu cục bộ.
 * INPUT: không có tham số.
 * OUTPUT: void.
 */
function triggerFileSelect() {
  fileInputRef.value?.click()
}

/*
 * CHỨC NĂNG: Ghi nhận tên file mẫu được chọn ở chế độ tĩnh và báo snackbar.
 * INPUT: event (InputEvent từ input type="file").
 * OUTPUT: void.
 */
function handleFileSelect(event) {
  const file = event.target?.files?.[0]
  if (!file)
    return

  selectedFileName.value = file.name
  snackbar.info(`Đã chọn tệp mẫu "${file.name}" (chế độ dữ liệu tĩnh).`)
}

/*
 * CHỨC NĂNG: Mô phỏng chạy quy trình Agent phân tích văn phong (dữ liệu tĩnh).
 * INPUT: không có tham số.
 * OUTPUT: void.
 */
function runAgentWorkflow() {
  isRunningAgent.value = true
  setTimeout(() => {
    isRunningAgent.value = false
    snackbar.success('Đã hoàn tất chạy mô phỏng AI Agent phân tích văn phong (dữ liệu tĩnh).')
  }, 550)
}

/*
 * CHỨC NĂNG: Sao chép chuỗi System Prompt DNA mẫu vào clipboard.
 * INPUT: không có tham số.
 * OUTPUT: Promise<void>.
 */
async function copySystemPrompt() {
  try {
    await navigator.clipboard.writeText(SYSTEM_PROMPT_PREVIEW)
    snackbar.success('Đã sao chép System Prompt DNA vào clipboard.')
  } catch {
    snackbar.info('Không thể truy cập clipboard trên trình duyệt này.')
  }
}

/*
 * CHỨC NĂNG: Mô phỏng thao tác lưu Writing Profile ở chế độ dữ liệu tĩnh.
 * INPUT: không có tham số.
 * OUTPUT: void.
 */
function saveWritingProfile() {
  snackbar.success(`Đã chuẩn bị lưu Writing Profile "${agentConfig.taskName}" (dữ liệu tĩnh, chưa kết nối API).`)
}
</script>

<template>
  <div>
    <!-- 1. Page Header chuẩn Vuexy -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-4">
      <div class="d-flex align-center">
        <VAvatar
          color="primary"
          variant="tonal"
          rounded
          size="46"
          class="me-3 flex-shrink-0"
        >
          <VIcon
            icon="tabler-robot"
            size="24"
          />
        </VAvatar>

        <div class="d-flex flex-column justify-center">
          <h4 class="text-h4 font-weight-medium mb-1">
            AI Agent phân tích văn phong
          </h4>
          <div class="text-body-1 text-medium-emphasis">
            Tự động đồng bộ và phân tích DNA văn phong, xây dựng hồ sơ Writing Profile bằng hệ agent thông minh.
          </div>
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-eye"
          @click="promptDialog = true"
        >
          Xem Prompt
        </VBtn>

        <VBtn
          variant="tonal"
          color="primary"
          prepend-icon="tabler-device-floppy"
          @click="saveWritingProfile"
        >
          Lưu Writing Profile
        </VBtn>

        <VBtn
          color="primary"
          prepend-icon="tabler-player-play"
          :loading="isRunningAgent"
          @click="runAgentWorkflow"
        >
          Chạy Agent
        </VBtn>
      </div>
    </div>

    <!-- 2. Hàng 4 thẻ KPI tổng quan -->
    <VRow class="mb-4">
      <VCol
        v-for="kpi in topKpis"
        :key="kpi.label"
        cols="12"
        sm="6"
        lg="3"
      >
        <VCard class="h-100">
          <VCardText class="d-flex align-center justify-space-between gap-2">
            <div class="d-flex align-center">
              <VAvatar
                :color="kpi.color"
                variant="tonal"
                size="42"
                rounded
                class="me-3 flex-shrink-0"
              >
                <VIcon
                  :icon="kpi.icon"
                  size="22"
                />
              </VAvatar>

              <div>
                <div class="text-body-2 text-medium-emphasis">
                  {{ kpi.label }}
                </div>
                <div class="text-h4 font-weight-medium">
                  {{ kpi.value }}
                </div>
              </div>
            </div>

            <VChip
              size="x-small"
              color="success"
              variant="tonal"
            >
              {{ kpi.trend }}
            </VChip>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- 3. Bố cục 2 cột chính (5/12 Trái + 7/12 Phải) -->
    <VRow>
      <!-- Cột trái: Thiết lập Agent & Nhật ký xử lý -->
      <VCol
        cols="12"
        lg="5"
      >
        <div class="d-flex flex-column gap-4 h-100">
          <!-- Card 1: Thiết lập Agent phân tích -->
          <VCard>
            <VCardItem>
              <template #prepend>
                <VAvatar
                  color="primary"
                  variant="tonal"
                  rounded
                  size="38"
                >
                  <VIcon
                    icon="tabler-wand"
                    size="20"
                  />
                </VAvatar>
              </template>

              <VCardTitle class="text-subtitle-1 font-weight-medium">
                Thiết lập Agent phân tích
              </VCardTitle>
              <VCardSubtitle class="text-body-2">
                Khai báo tác vụ, nguồn dữ liệu và phạm vi phân tích văn phong.
              </VCardSubtitle>
            </VCardItem>

            <VCardText>
              <VRow class="mb-4">
                <VCol
                  cols="12"
                  sm="6"
                >
                  <AppTextField
                    v-model="agentConfig.taskName"
                    label="Tên tác vụ *"
                    placeholder="Nhập tên tác vụ phân tích..."
                  />
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <AppSelect
                    v-model="agentConfig.contentType"
                    label="Loại nội dung *"
                    :items="contentTypeOptions"
                    prepend-inner-icon="tabler-file-text"
                  />
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <AppSelect
                    v-model="agentConfig.objective"
                    label="Mục tiêu phân tích *"
                    :items="objectiveOptions"
                    prepend-inner-icon="tabler-target"
                  />
                </VCol>

                <VCol
                  cols="12"
                  sm="6"
                >
                  <AppSelect
                    v-model="agentConfig.dataSource"
                    label="Nguồn dữ liệu *"
                    :items="dataSourceOptions"
                    prepend-inner-icon="tabler-database"
                  />
                </VCol>
              </VRow>

              <!-- 3 Tabs nguồn dữ liệu -->
              <VTabs
                v-model="inputSourceTab"
                show-arrows
              >
                <VTab value="paste">
                  <VIcon
                    icon="tabler-clipboard-text"
                    size="18"
                    class="me-2"
                  />
                  Dán nội dung
                </VTab>
                <VTab value="url">
                  <VIcon
                    icon="tabler-link"
                    size="18"
                    class="me-2"
                  />
                  Từ URL
                </VTab>
                <VTab value="file">
                  <VIcon
                    icon="tabler-file-upload"
                    size="18"
                    class="me-2"
                  />
                  Từ File
                </VTab>
              </VTabs>

              <VDivider class="my-4" />

              <VWindow v-model="inputSourceTab">
                <!-- Tab 1: Dán nội dung -->
                <VWindowItem value="paste">
                  <div class="border rounded pa-3">
                    <div class="d-flex align-center flex-wrap gap-1 pb-2 mb-3 border-b">
                      <IconBtn
                        size="small"
                        aria-label="In đậm"
                      >
                        <VIcon
                          icon="tabler-bold"
                          size="16"
                        />
                      </IconBtn>
                      <IconBtn
                        size="small"
                        aria-label="In nghiêng"
                      >
                        <VIcon
                          icon="tabler-italic"
                          size="16"
                        />
                      </IconBtn>
                      <IconBtn
                        size="small"
                        aria-label="Gạch chân"
                      >
                        <VIcon
                          icon="tabler-underline"
                          size="16"
                        />
                      </IconBtn>
                      <IconBtn
                        size="small"
                        aria-label="Gạch ngang"
                      >
                        <VIcon
                          icon="tabler-strikethrough"
                          size="16"
                        />
                      </IconBtn>
                      <VDivider
                        vertical
                        class="mx-1"
                      />
                      <IconBtn
                        size="small"
                        aria-label="Căn trái"
                      >
                        <VIcon
                          icon="tabler-align-left"
                          size="16"
                        />
                      </IconBtn>
                      <IconBtn
                        size="small"
                        aria-label="Căn giữa"
                      >
                        <VIcon
                          icon="tabler-align-center"
                          size="16"
                        />
                      </IconBtn>
                      <IconBtn
                        size="small"
                        aria-label="Căn phải"
                      >
                        <VIcon
                          icon="tabler-align-right"
                          size="16"
                        />
                      </IconBtn>
                      <IconBtn
                        size="small"
                        aria-label="Căn đều"
                      >
                        <VIcon
                          icon="tabler-align-justified"
                          size="16"
                        />
                      </IconBtn>
                    </div>

                    <AppTextarea
                      v-model="sampleInputText"
                      label="Nội dung mẫu phân tích"
                      placeholder="Dán hoặc nhập nội dung mẫu để agent phân tích văn phong..."
                      rows="4"
                      class="mb-4"
                    />

                    <div class="d-flex justify-space-between align-center flex-wrap gap-2">
                      <span class="text-caption text-medium-emphasis">
                        Số từ: {{ computedWordCount }}
                      </span>

                      <VBtn
                        color="primary"
                        prepend-icon="tabler-player-play"
                        :loading="isRunningAgent"
                        @click="runAgentWorkflow"
                      >
                        Khởi chạy agent
                      </VBtn>
                    </div>
                  </div>
                </VWindowItem>

                <!-- Tab 2: Từ URL -->
                <VWindowItem value="url">
                  <div class="border rounded pa-4">
                    <AppTextField
                      v-model="sampleUrl"
                      label="Đường dẫn bài viết mẫu"
                      placeholder="https://blog.huethoima.vn/mot-ngay-chay-xuong"
                      prepend-inner-icon="tabler-world"
                      class="mb-4"
                    />
                    <div class="d-flex justify-end">
                      <VBtn
                        color="primary"
                        prepend-icon="tabler-player-play"
                        :loading="isRunningAgent"
                        @click="runAgentWorkflow"
                      >
                        Quét URL &amp; Chạy Agent
                      </VBtn>
                    </div>
                  </div>
                </VWindowItem>

                <!-- Tab 3: Từ File -->
                <VWindowItem value="file">
                  <input
                    ref="fileInputRef"
                    type="file"
                    accept=".docx,.txt,.md,.pdf"
                    class="d-none"
                    @change="handleFileSelect"
                  >
                  <div
                    class="upload-dropzone rounded pa-6 text-center cursor-pointer"
                    @click="triggerFileSelect"
                  >
                    <VAvatar
                      color="primary"
                      variant="tonal"
                      size="48"
                      rounded
                      class="mb-3"
                    >
                      <VIcon
                        icon="tabler-cloud-upload"
                        size="24"
                      />
                    </VAvatar>

                    <div class="text-body-1 font-weight-medium mb-1">
                      {{ selectedFileName || 'Tải lên tệp bài viết mẫu (.DOCX, .TXT, .MD, .PDF)' }}
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      Bấm để chọn tệp mẫu từ máy tính
                    </div>
                  </div>
                </VWindowItem>
              </VWindow>
            </VCardText>
          </VCard>

          <!-- Card 2: Nhật ký xử lý của Agent -->
          <AgentLogCard :logs="agentLogs" />
        </div>
      </VCol>

      <!-- Cột phải: Thông tin văn phong (Writing Profile) 7 tabs -->
      <VCol
        cols="12"
        lg="7"
      >
        <WritingProfileResultCard />
      </VCol>
    </VRow>

    <!-- Dialog xem System Prompt DNA -->
    <VDialog
      v-model="promptDialog"
      max-width="640"
    >
      <VCard>
        <VCardItem>
          <VCardTitle class="text-subtitle-1 font-weight-medium">
            System Prompt DNA — Huệ thôi mà
          </VCardTitle>
          <VCardSubtitle class="text-body-2">
            Chuỗi hướng dẫn hệ thống trích xuất sẵn cho AI Writer
          </VCardSubtitle>

          <template #append>
            <IconBtn
              aria-label="Đóng hộp thoại"
              @click="promptDialog = false"
            >
              <VIcon icon="tabler-x" />
            </IconBtn>
          </template>
        </VCardItem>

        <VDivider />

        <VCardText>
          <div class="border rounded pa-4 prompt-code-box text-body-2">
            {{ SYSTEM_PROMPT_PREVIEW }}
          </div>
        </VCardText>

        <VDivider />

        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-copy"
            @click="copySystemPrompt"
          >
            Sao chép
          </VBtn>
          <VBtn
            color="primary"
            @click="promptDialog = false"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.upload-dropzone {
  border: 1px dashed rgba(var(--v-theme-primary), 0.45);
  background: rgba(var(--v-theme-primary), 0.04);
}

.prompt-code-box {
  white-space: pre-line;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}
</style>
