<!--
  =====================================================================
  CHỨC NĂNG FILE: Cụm 3 tab nạp bài viết mẫu (`paste` / `url` / `file`)
  và danh sách bài mẫu đã nạp trong `WritingProfileEditor.vue`.
  =====================================================================

  Hỗ trợ:
  - Tab Dán nội dung: nhãn mẫu, nội dung, đếm từ, nút Thêm mẫu & Khởi chạy Agent.
  - Tab Từ URL: nhập nhiều URL tối đa `maxUrlRows`, badge số từ đã trích, Quét URL.
  - Tab Từ File: chọn tệp `.docx/.txt/.md` + nút tải file mẫu `.txt` theo loại nội dung.
  - Danh sách bài mẫu đã nạp kèm tổng số từ và nút xóa từng mẫu.

  CÁC HÀM/COMPUTED TRONG FILE:
  - findUrlRowMatchedSample(): Tìm mẫu đã trích xuất tương ứng với một dòng URL.
  - triggerFileSelect() / onNativeFileChange(): Mở hộp chọn file & phát `selectFile`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : v-model `sourceTab`, `pasteLabel`, `pasteText`, các props `samples`,
  `urlRows`, `maxSamples`, `maxUrlRows`, `canAddUrlRow`, `pasteWordCount`,
  `totalQueuedWords`, `extractingSource`, `analyzing`, `selectedFileName`,
  `sampleTemplate`.
  - OUTPUT: Emit `addPaste`, `addUrlRow`, `updateUrlRow`, `removeUrlRow`,
  `extractUrl`, `selectFile`, `downloadTemplate`, `removeSample`, `runAgent`.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'

const props = defineProps({
  samples: {
    type: Array,
    default: () => [],
  },
  urlRows: {
    type: Array,
    default: () => [],
  },
  maxSamples: {
    type: Number,
    default: 5,
  },
  maxUrlRows: {
    type: Number,
    default: 5,
  },
  canAddUrlRow: {
    type: Boolean,
    default: true,
  },
  pasteWordCount: {
    type: Number,
    default: 0,
  },
  totalQueuedWords: {
    type: Number,
    default: 0,
  },
  extractingSource: {
    type: Boolean,
    default: false,
  },
  analyzing: {
    type: Boolean,
    default: false,
  },
  selectedFileName: {
    type: String,
    default: '',
  },
  sampleTemplate: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits([
  'addPaste',
  'addUrlRow',
  'updateUrlRow',
  'removeUrlRow',
  'extractUrl',
  'selectFile',
  'downloadTemplate',
  'removeSample',
  'runAgent',
])

const sourceTab = defineModel('sourceTab', { type: String, default: 'paste' })
const pasteLabel = defineModel('pasteLabel', { type: String, default: '' })
const pasteText = defineModel('pasteText', { type: String, default: '' })

const fileInputRef = ref(null)

/**
 * CHỨC NĂNG: Tìm bản ghi mẫu URL đã nạp khớp với một dòng trong `urlRows`.
 */
function findUrlRowMatchedSample(row) {
  const clean = String(row?.url || '').trim()
  if (!clean || !row?.loadedUrl || clean !== row.loadedUrl)
    return null

  return props.samples.find(s => s.source_type === 'url' && s.source_url === row.loadedUrl) || null
}

/**
 * CHỨC NĂNG: Mở cửa sổ chọn file của trình duyệt.
 */
function triggerFileSelect() {
  fileInputRef.value?.click()
}

/**
 * CHỨC NĂNG: Đọc file được chọn, phát sự kiện lên cha rồi reset input file.
 */
function onNativeFileChange(event) {
  const file = event.target?.files?.[0]
  if (file)
    emit('selectFile', file)

  event.target.value = ''
}
</script>

<template>
  <div>
    <!-- 3 Tabs nguồn dữ liệu -->
    <VTabs
      v-model="sourceTab"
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

    <VWindow v-model="sourceTab">
      <!-- Tab 1: Dán nội dung -->
      <VWindowItem value="paste">
        <div class="border rounded pa-4">
          <AppTextField
            v-model="pasteLabel"
            label="Nhãn bài mẫu (tùy chọn)"
            placeholder="vd: Bài bán hàng gần nhất..."
            density="compact"
            class="mb-3"
          />

          <AppTextarea
            v-model="pasteText"
            label="Nội dung mẫu phân tích"
            placeholder="Dán hoặc nhập nội dung mẫu (giữ nguyên xuống dòng, gạch đầu dòng) để agent phân tích văn phong..."
            rows="5"
            class="mb-4"
          />

          <div class="d-flex justify-space-between align-center flex-wrap gap-2">
            <span class="text-caption text-medium-emphasis">
              Số từ: {{ pasteWordCount }}
            </span>

            <div class="d-flex gap-2">
              <VBtn
                variant="tonal"
                color="secondary"
                prepend-icon="tabler-plus"
                @click="emit('addPaste')"
              >
                Thêm mẫu
              </VBtn>

              <VBtn
                color="primary"
                prepend-icon="tabler-player-play"
                :loading="analyzing"
                @click="emit('runAgent')"
              >
                Khởi chạy agent
              </VBtn>
            </div>
          </div>
        </div>
      </VWindowItem>

      <!-- Tab 2: Từ URL (nhiều đường dẫn + nút Thêm đường dẫn) -->
      <VWindowItem value="url">
        <div class="border rounded pa-4">
          <div class="d-flex justify-space-between align-center gap-2 mb-3">
            <span class="text-caption text-medium-emphasis">
              Nhập tối đa {{ maxUrlRows }} đường dẫn bài viết mẫu ({{ urlRows.length }}/{{ maxUrlRows }})
            </span>

            <VBtn
              size="x-small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-plus"
              :disabled="!canAddUrlRow || extractingSource"
              @click="emit('addUrlRow')"
            >
              Thêm đường dẫn
            </VBtn>
          </div>

          <div class="d-flex flex-column gap-3 mb-4">
            <div
              v-for="(row, uIdx) in urlRows"
              :key="uIdx"
              class="d-flex align-end gap-2"
            >
              <AppTextField
                :model-value="row.url"
                :label="urlRows.length > 1 ? `Đường dẫn bài viết mẫu #${uIdx + 1}` : 'Đường dẫn bài viết mẫu'"
                placeholder="https://example.com/bai-viet-mau"
                prepend-inner-icon="tabler-world"
                class="flex-grow-1"
                @update:model-value="emit('updateUrlRow', uIdx, $event)"
              >
                <template
                  v-if="findUrlRowMatchedSample(row)"
                  #append-inner
                >
                  <VChip
                    size="x-small"
                    color="success"
                    variant="tonal"
                    prepend-icon="tabler-check"
                    class="flex-shrink-0"
                  >
                    {{ findUrlRowMatchedSample(row).word_count || 0 }} từ
                  </VChip>
                </template>
              </AppTextField>

              <IconBtn
                v-if="urlRows.length > 1 || row.url.trim() || row.loadedUrl"
                size="small"
                color="error"
                variant="text"
                aria-label="Xóa đường dẫn"
                class="mb-1 flex-shrink-0"
                @click="emit('removeUrlRow', uIdx)"
              >
                <VIcon
                  icon="tabler-x"
                  size="18"
                />
              </IconBtn>
            </div>
          </div>

          <div class="d-flex justify-end flex-wrap gap-2">
            <VBtn
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-download"
              :loading="extractingSource"
              @click="emit('extractUrl')"
            >
              Quét URL
            </VBtn>
            <VBtn
              color="primary"
              prepend-icon="tabler-player-play"
              :loading="analyzing || extractingSource"
              @click="emit('runAgent')"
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
          accept=".docx,.txt,.md,.markdown"
          class="d-none"
          @change="onNativeFileChange"
        >
        <div
          class="upload-dropzone rounded pa-6 text-center cursor-pointer"
          @click="triggerFileSelect"
        >
          <VProgressCircular
            v-if="extractingSource"
            indeterminate
            color="primary"
            class="mb-2"
          />
          <VAvatar
            v-else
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
            {{ selectedFileName || 'Tải lên tệp bài viết mẫu (.DOCX, .TXT, .MD)' }}
          </div>
          <div class="text-caption text-medium-emphasis">
            Bấm để chọn tệp mẫu — hệ thống tự trích văn bản sạch vào danh sách mẫu
          </div>
        </div>

        <div
          v-if="sampleTemplate"
          class="mt-3 border rounded pa-3 d-flex flex-wrap align-center justify-space-between gap-3"
        >
          <div class="text-caption text-medium-emphasis">
            Tải file cấu trúc chuẩn (.txt) cho loại <strong>{{ sampleTemplate.label }}</strong> để AI kết xuất dữ liệu đúng mẫu.
          </div>

          <VBtn
            variant="tonal"
            color="primary"
            size="small"
            prepend-icon="tabler-download"
            @click.stop="emit('downloadTemplate')"
          >
            Tải file mẫu .txt
          </VBtn>
        </div>
      </VWindowItem>
    </VWindow>

    <!-- Danh sách bài mẫu đã nạp -->
    <div
      v-if="samples.length"
      class="mt-4"
    >
      <div class="d-flex justify-space-between align-center mb-2">
        <span class="text-caption font-weight-semibold text-medium-emphasis">
          Bài mẫu đã nạp ({{ samples.length }}/{{ maxSamples }})
        </span>
        <span class="text-caption text-medium-emphasis">
          Tổng: {{ totalQueuedWords }} từ
        </span>
      </div>

      <div class="d-flex flex-column gap-2">
        <div
          v-for="(sample, idx) in samples"
          :key="idx"
          class="border rounded pa-2 d-flex justify-space-between align-center gap-2"
        >
          <div
            class="d-flex align-center gap-2 flex-grow-1 overflow-hidden"
            style="min-inline-size: 0;"
          >
            <VChip
              size="x-small"
              color="primary"
              variant="tonal"
              class="flex-shrink-0"
            >
              {{ sample.source_type }}
            </VChip>
            <span class="text-body-2 text-truncate">
              {{ sample.source_label || `Mẫu #${idx + 1}` }}
            </span>
          </div>

          <div class="d-flex align-center gap-2 flex-shrink-0">
            <span class="text-caption text-medium-emphasis">
              {{ sample.word_count || 0 }} từ
            </span>
            <IconBtn
              size="x-small"
              color="error"
              aria-label="Xóa mẫu"
              @click="emit('removeSample', idx)"
            >
              <VIcon
                icon="tabler-x"
                size="15"
              />
            </IconBtn>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.upload-dropzone {
  border: 1px dashed rgba(var(--v-theme-primary), 0.45);
  background: rgba(var(--v-theme-primary), 0.04);
}
</style>
