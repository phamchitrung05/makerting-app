# Kiến trúc Chuẩn: Laravel + Vue 3 (Vuexy / Vuetify 3)

> **Mục đích:** Tài liệu tham chiếu kiến trúc cốt lõi (UI/UX, Typography, Header, Card, Dialog, Viewport và Backend Boundary) dùng để khởi tạo và duy trì chuẩn mực cho project mới sử dụng nền tảng **Laravel + Vue 3 (Vuexy Admin Template)**.

---

## 1. Bức tranh Tổng thể & Nguyên tắc Boundary

```mermaid
flowchart LR
    subgraph Browser["Trình duyệt (Client)"]
        Public["Public Website (Blade SSR - SEO)"]
        Admin["Admin SPA (Vue 3 + Vuetify 3 + Pinia)"]
    end

    subgraph Server["Laravel Backend (Source of Truth)"]
        WebRoutes["routes/web.php"]
        ApiRoutes["routes/api.php (Sanctum)"]
        Actions["Actions / Services / Policies"]
        DB[("Database & Storage")]
    end

    Public --> WebRoutes --> Actions
    Admin --> ApiRoutes --> Actions --> DB
```

### Nguyên tắc cốt lõi:
1. **Laravel là Source of Truth duy nhất** cho: Authentication, Authorization (Spatie Permission/Policy), Validation nghiệp vụ và toàn vẹn dữ liệu.
2. **Frontend Admin (Vue 3):**
   - Sử dụng **Vue 3 Composition API** với `<script setup>` và **JavaScript** thuần nhất.
   - **Page (`../../resources/js/pages`)** chỉ đóng vai trò bề mặt ghép nối (composition surface): đọc route params, gọi Pinia store/service và điều hướng.
   - **Views/Components (`../../resources/js/views`)** chứa form, bảng, bộ lọc, dialog và các khối giao diện chi tiết.
   - **Không gọi API trực tiếp trong `<template>`**; mọi HTTP request đi qua `resources/js/services/<domain>.js` và unwrap dữ liệu tại boundary.
   - **Pinia làm trung gian cho trang nhiều cột/vùng:** Trang có nhiều vùng phối hợp (`Sidebar | List/Grid | Detail`) sử dụng Pinia Store làm nguồn sự thật duy nhất (Single Source of Truth) thay vì truyền `props`/`emits` dây chuyền hoặc tạo `ref()` bản sao ở `pages/` (xem chi tiết tại [Mục 5.2](#52-chuẩn-giao-tiếp-đa-vùng--quản-lý-state-bằng-pinia-bắt-buộc)).

---

## 2. Hệ thống Typography & Font Size Scale (Bắt buộc)

Để tránh tình trạng mỗi trang một cỡ chữ hoặc vỡ giao diện khi chuyển đổi Light/Dark mode, toàn bộ ứng dụng tuân thủ nghiêm ngặt thang đo chữ của Vuexy/Vuetify:

| Cấp độ hiển thị | Class Vuetify chuẩn | Kích thước tương đương | Ngữ cảnh sử dụng |
| :--- | :--- | :--- | :--- |
| **Tiêu đề Trang (Page Header)** | `text-h4 font-weight-medium` | `1.5rem` (~24px) | Tiêu đề chính ở góc trên bên trái mỗi trang Admin |
| **Tiêu đề Card / Section** | `text-subtitle-1 font-weight-medium` *(hoặc `text-body-1`)* | `1rem` (~16px) | Tiêu đề các khối `VCard`, nhóm thông tin trong Dialog |
| **Nội dung chính / Form Label** | `text-body-1` | `0.9375rem` (~15px) | Nhãn input, văn bản chính, tiêu đề dòng chính trong bảng |
| **Nội dung phụ / Helper / Table Cell** | `text-body-2` | `0.875rem` (~14px) | Mô tả dưới tiêu đề, nội dung cột phụ trong bảng, ghi chú |
| **Meta / Badge / Timestamp** | `text-caption` | `0.75rem` (~12px) | Nhãn trạng thái nhỏ, thời gian, bộ đếm ký tự, chú thích phụ |

> [!IMPORTANT]
> **3 Quy tắc cấm kỵ về CSS & Màu sắc:**
> 1. **Không dùng `font-size` inline** (như `style="font-size: 13px"`) hoặc tự tạo class font-size ngẫu nhiên.
> 2. **Không ép cứng màu chữ sang đen/trắng** (như `color: #000` hay `background: #fff`). Luôn dùng biến theme của Vuetify (`text-high-emphasis`, `text-medium-emphasis`, `text-disabled`, `rgb(var(--v-theme-surface))`) để **Dark Mode** hoạt động tự động 100%.
> 3. **Icon đồng bộ:** Sử dụng bộ icon **Tabler (`tabler-*`)** xuyên suốt toàn project; không trộn lẫn `mdi-*` cho các thao tác tìm kiếm, đóng mở hay điều hướng.

---

## 3. Chuẩn Giao diện Trang Admin (Header, Layout & Card)

Mọi trang Thêm/Sửa (Add/Edit) hoặc Chi tiết trong Admin đều lấy cấu trúc chuẩn của trang **eCommerce Product Add** làm nguồn tham chiếu duy nhất.

### 3.1. Cấu trúc Page Header chuẩn
Luôn đặt ở đầu trang, phía trên lưới `VRow`, cách nội dung bên dưới một khoảng `mb-6`:

```vue
<div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
  <div class="d-flex flex-column justify-center">
    <h4 class="text-h4 font-weight-medium">
      Tiêu đề Trang (VD: Thêm bài viết mới)
    </h4>
    <div class="text-body-1">
      Mô tả ngắn gọn chức năng hoặc ngữ cảnh của trang
    </div>
  </div>

  <div class="d-flex gap-4 align-center flex-wrap">
    <VBtn
      variant="tonal"
      color="secondary"
    >
      Hủy bỏ
    </VBtn>
    <VBtn
      variant="tonal"
      color="primary"
    >
      Lưu nháp
    </VBtn>
    <VBtn
      variant="flat"
      color="primary"
    >
      Xuất bản
    </VBtn>
  </div>
</div>
```

### 3.2. Bố cục Lưới 2 Cột (8 / 4 Grid Layout)
- **Cột chính (`VCol cols="12" md="8"`):** Chứa các thông tin cốt lõi, trình soạn thảo nội dung (Editor), cấu hình chi tiết, bộ sưu tập ảnh.
- **Cột phụ (`VCol cols="12" md="4"`):** Chứa trạng thái xuất bản, phân loại (Category/Tag), cài đặt lịch đăng, thumbnail đại diện.
- **Khoảng cách chuẩn giữa các Card:** Luôn dùng `class="mb-6"`.

### 3.3. Quy chuẩn sử dụng `VCard`
Không tự ý thêm `rounded="xl"`, `elevation="0"`, `border` hoặc đổi màu nền tiêu đề Card trừ khi thiết kế đặc thù yêu cầu.

#### Mẫu 1: Card đơn giản chỉ có tiêu đề
```vue
<VCard
  title="Thông tin chung"
  class="mb-6"
>
  <VCardText>
    <!-- Các trường nhập liệu -->
  </VCardText>
</VCard>
```

#### Mẫu 2: Card có nút thao tác hoặc Badge ở góc phải Header
```vue
<VCard class="mb-6">
  <VCardItem>
    <template #title>
      Cấu hình nâng cao
    </template>
    <template #append>
      <VChip
        size="small"
        color="primary"
        label
      >
        Tự động
      </VChip>
    </template>
  </VCardItem>

  <VCardText>
    <!-- Các trường nhập liệu -->
  </VCardText>
</VCard>
```

### 3.4. Quy chuẩn Form Controls & Segmented Buttons
1. **Ưu tiên dùng Wrapper của Vuexy:**
   - Luôn dùng `AppTextField`, `AppTextarea`, `AppSelect`, `AppCombobox`, `AppDateTimePicker` thay vì `VTextField`, `VSelect` thô.
   - Truyền nhãn trực tiếp qua prop `label="..."` của `App*` component. Chỉ dùng `<VLabel>` rời khi bọc một nhóm control tùy chỉnh không có prop `label`.
2. **Nút chọn chế độ (Segmented Button Group):**
   - Tránh dùng `VBtnToggle` với `variant="outlined"` vì dễ mất màu nền active trong theme Vuexy.
   - Sử dụng cụm nút bọc trong khung viền mảnh với `:variant="isActive ? 'flat' : 'text'"` và `:color="isActive ? 'primary' : 'secondary'"` để hiển thị trạng thái đang chọn rõ ràng nhất.

### 3.5. Checklist Chuẩn hóa Trang Admin nhanh (Áp dụng từ `product/add`)

Phần này là **bản tóm tắt thực chiến** đã áp dụng khi chuẩn hóa trang `Modules/Settings` — dùng lại cho mọi trang Admin mới hoặc refactor trang cũ.

#### a) Cấu trúc khung trang
```vue
<template>
  <div>                                          <!-- KHÔNG bọc VContainer/pa-* -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">Tiêu đề trang</h4>
        <div class="text-body-1">Mô tả ngắn chức năng</div>
      </div>
      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn variant="tonal" color="secondary">Phụ</VBtn>
        <VBtn>Chính</VBtn>                         <!-- default flat primary, KHÔNG size="small" -->
      </div>
    </div>
    <VRow> ... </VRow>
  </div>
</template>
```

#### b) Quy tắc VCard (bắt buộc)
| Thuộc tính | Giá trị chuẩn | Ghi chú |
| :--- | :--- | :--- |
| `elevation` | **mặc định (6)** | ❌ `elevation="0"` — đổ bóng tự nhiên |
| `border` | **không** | ❌ `border` — card tự có shadow |
| `rounded` | **mặc định (6px)** | ❌ `rounded="xl"`/`"lg"` trên card |
| `padding` | **`VCardText` = 20px** | ❌ `pa-5`/`pa-3` trên card |
| `title`/`subtitle` | prop của VCard | ❌ `<div>` + class thủ công |
| spacing giữa card | `class="mb-6"` | 24px đồng nhất |

> [!IMPORTANT]
> **Quy tắc VCard nằm trong Tabs (`VWindow` / `VTabs`):**
> Mặc định thẻ `<VWindow>` của Vuetify có `overflow: hidden` để phục vụ hiệu ứng trượt (transition). Nếu đặt `<VCard>` trực tiếp bên trong `<VWindowItem>` (đặc biệt khi không có đệm `<VRow><VCol>`), **bóng đổ (`box-shadow`) ở 4 cạnh sẽ bị cắt phẳng lì 100%**.
> Để xử lý, bắt buộc áp dụng 1 trong 2 phương án chuẩn sau:
> 
> * **Phương án 1 (Khuyến nghị — Giữ 100% hiệu ứng trượt ngang mượt mà):**
>   Thêm class mở rộng padding-box bù trừ margin trên `<VWindow>`:
>   ```vue
>   <VWindow v-model="activeTab" class="tab-window-overflow-fix">
>     ...
>   </VWindow>
>   ```
>   ```scss
>   /* Scoped SCSS: Nới rộng vùng hiển thị 16px ở 4 cạnh để bóng tỏa tự nhiên, 
>    * margin -16px bù lại để card vẫn thẳng hàng tuyệt đối với layout bên ngoài */
>   .tab-window-overflow-fix {
>     padding: 16px;
>     margin: -16px;
>   }
>   ```
> 
> * **Phương án 2 (Khi không cần hiệu ứng trượt chuyển tab):**
>   Dùng class dựng sẵn của Vuexy:
>   ```vue
>   <VWindow v-model="activeTab" class="disable-tab-transition">
>   ```
>   Class này sẽ áp dụng `overflow: unset !important` nhưng sẽ vô hiệu hóa hoàn toàn animation trượt ngang giữa các tab.
>
> * **Lưu ý thêm về border:** Tuyệt đối không gắn prop `border` vào `<VCard>` khi dùng theme đổ bóng (elevation 6). Chỉ dùng class `border` cho các khối `<div>` con phụ bên trong `VCardText`.

#### c) Form & Field
- `label="..."` prop của `App*` → tự render `VLabel` `text-body-2`; ❌ `<label class="text-caption font-weight-bold">` thủ công.
- Bỏ `density="compact"`, `hide-details`, `variant="outlined"` trên `App*` → size **normal**.
- `VIcon` dùng `icon="tabler-x"` prop, ❌ text node `<VIcon>tabler-x</VIcon>`.

#### d) Icon, màu, spacing
- Icon: **chỉ `tabler-*`**, ❌ `mdi-*`.
- Màu: `color="primary"|"secondary"` hoặc `rgba(var(--v-theme-primary), .x)`; ❌ hex cứng `#7367F0`/`#e8e5ff`.
- Spacing: dùng logical `me-*`/`ms-*`/`pe-*`/`ps-*`; ❌ physical `mr-*`/`ml-*`/`pr-*`/`pl-*` (ESLint `vue/no-restricted-class`).
- Nút: `variant="flat"|"tonal"|"outlined"` + `color="primary"|"secondary"`; ❌ `class="text-none rounded-lg px-4 bg-white"` + màu hex.

#### e) Typography
- Page header: `text-h4 font-weight-medium`; subtitle: `text-body-1`.
- Card/section title: `text-subtitle-1 font-weight-medium` hoặc prop `title`.
- Label/field: `text-body-2`; meta/helper: `text-caption`.
- ❌ `style="font-size: Xpx !important"` và `font-weight-bold` trên label/title.

> ✅ **Kiểm nhanh trước khi commit:** `eslint` sạch (0 lỗi) + `npm run build` xanh + không còn `mdi-`, `font-size:`, `elevation="0"`, `density="compact"`, `mr-`/`pr-`, hex `#7367F0`/`#f4f2fe`.

---

## 4. Chuẩn Kiến trúc Dialog 3 Vùng (`AppDialogLayout`)

Mọi Dialog trong ứng dụng (tạo mới, chỉnh sửa, xem chi tiết, xác nhận xóa, chọn media) **bắt buộc** dùng khung 3 vùng cố định:
1. **Header cố định** ở trên cùng.
2. **Nút đóng `DialogCloseBtn` (chữ X)** nổi ở góc ngoài bên phải `VCard` (không bị cắt bởi `overflow: hidden`).
3. **Body ở giữa là vùng duy nhất được cuộn (`overflow-y: auto`)**.
4. **Footer cố định** ở dưới cùng chứa các nút hành động (`Hủy`, `Lưu`, `Xác nhận`). Không bao giờ đặt nút Submit ở đáy một form dài bên trong vùng cuộn.

### 4.1. Mã nguồn Component gốc `components/dialogs/AppDialogLayout.vue`
Copy nguyên file này vào `resources/js/components/dialogs/AppDialogLayout.vue` ở project mới:

```vue
<!--
  =====================================================================
  CHỨC NĂNG FILE: Khung ba vùng bắt buộc cho dialog của ứng dụng.
  =====================================================================
  CÁC HÀM/METHOD TRONG FILE: requestClose() phát yêu cầu đóng nếu không bị khóa.
  INPUT/OUTPUT CỦA CLASS (tổng thể): title/subtitle, header/content/footer slots
  -> header và footer cố định; chỉ body được cuộn trong chiều cao dialog.
  Nút X dùng DialogCloseBtn nổi ngoài góc card; attrs được chuyển vào VCard.
  bodyScroll=false dành cho picker chia panel, scrollbar vẫn nằm trong body.
  OUTPUT: close để caller xử lý trạng thái, cảnh báo bản chưa lưu và lifecycle.
  SIDE EFFECT: không tự đóng, reset form hoặc gọi API.
  =====================================================================
-->
<script setup>
import DialogCloseBtn from '@/@core/components/DialogCloseBtn.vue'

const props = defineProps({
  title: { type: String, default: '' },
  subtitle: { type: String, default: '' },
  closeLabel: { type: String, default: 'Đóng dialog' },
  closeDisabled: { type: Boolean, default: false },
  bodyScroll: { type: Boolean, default: true },
})

const emit = defineEmits(['close'])

defineOptions({ inheritAttrs: false })

function requestClose() {
  if (!props.closeDisabled) emit('close')
}
</script>

<template>
  <DialogCloseBtn
    :aria-label="props.closeLabel"
    :disabled="props.closeDisabled"
    @click="requestClose"
  />
  <VCard
    v-bind="$attrs"
    class="app-dialog-layout"
  >
    <header class="app-dialog-layout__header">
      <div class="app-dialog-layout__heading">
        <slot name="header">
          <VCardItem
            :title="props.title"
            :subtitle="props.subtitle || undefined"
          />
        </slot>
      </div>
    </header>
    <VDivider />
    <div
      class="app-dialog-layout__body"
      :class="{ 'app-dialog-layout__body--panels': !props.bodyScroll }"
    >
      <slot />
    </div>
    <VDivider />
    <footer class="app-dialog-layout__footer">
      <slot name="footer">
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="props.closeDisabled"
            @click="requestClose"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </slot>
    </footer>
    <slot name="overlay" />
  </VCard>
</template>

<style scoped>
.app-dialog-layout {
  position: relative;
  display: flex;
  flex-direction: column;
  max-block-size: 100%;
  min-block-size: 0;
  overflow: hidden !important;
}

.app-dialog-layout__header,
.app-dialog-layout__footer {
  flex: 0 0 auto;
  min-inline-size: 0;
}

.app-dialog-layout__header {
  display: flex;
  align-items: flex-start;
}

.app-dialog-layout__heading {
  flex: 1 1 auto;
  min-inline-size: 0;
}

.app-dialog-layout__heading :deep(.v-card-title),
.app-dialog-layout__heading :deep(.v-card-subtitle) {
  overflow-wrap: anywhere;
  white-space: normal;
}

.app-dialog-layout__body {
  flex: 1 1 auto;
  min-block-size: 0;
  min-inline-size: 0;
  overflow: hidden auto;
  overscroll-behavior: contain;
}

.app-dialog-layout__body > :deep(.v-card-text) {
  overflow: visible;
}

.app-dialog-layout__body--panels {
  flex: 1 1 0%;
  overflow: hidden;
}

.app-dialog-layout__footer :deep(.v-card-actions) {
  flex-wrap: wrap;
  gap: 12px;
  padding: 16px 24px;
}

.app-dialog-layout__footer :deep(.v-btn) {
  max-inline-size: 100%;
}

.app-dialog-layout__footer :deep(.v-btn__content) {
  white-space: normal;
}
</style>
```

### 4.2. Mẫu sử dụng Dialog chuẩn trong Feature
- Dùng `useId()` liên kết `<VForm :id="formId">` với nút `<VBtn type="submit" :form="formId">` ở `#footer` để giữ nguyên tính năng nhấn phím Enter và kiểm tra validation.
- Chỉ dọn dẹp dữ liệu form ở sự kiện `@after-leave` của `VDialog` để giao diện không bị giật trống rỗng khi hiệu ứng đóng đang chạy.

```vue
<script setup>
import { ref, useId } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const isOpen = defineModel({ type: Boolean, default: false })
const saving = ref(false)
const formId = useId()

function requestClose() {
  if (!saving.value) isOpen.value = false
}

function resetAfterLeave() {
  if (isOpen.value) return
  // Reset form state tại đây sau khi animation đóng đã hoàn tất
}

async function handleSubmit() {
  saving.value = true
  try {
    // Gọi API lưu dữ liệu
    isOpen.value = false
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="680"
    scrollable
    :persistent="saving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Tạo dữ liệu mới"
      subtitle="Điền thông tin chi tiết bên dưới"
      :close-disabled="saving"
      @close="requestClose"
    >
      <VCardText>
        <VForm
          :id="formId"
          @submit.prevent="handleSubmit"
        >
          <!-- Các trường AppTextField, AppSelect... -->
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="saving"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
            :loading="saving"
          >
            Lưu thay đổi
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
```

> [!TIP]
> **Mẹo chống tràn chữ ở Sidebar nhiều bước (Wizard Dialog):**
> Khi tạo Dialog có thanh menu bước bên trái (như Wizard 2 cột), luôn đặt `min-inline-size: 0; overflow: hidden;` cho phần tử flex chứa text tiêu đề bước để chữ dài tự động xuống dòng hoặc cắt gọn (`text-truncate`), không bao giờ tràn ra ngoài nền active.

---

## 5. Chuẩn Viewport Cố định & Scrollbar (Cho trang Media / Quản lý File / Chat)

Khi xây dựng các trang ứng dụng có bố cục nhiều cột chạm nhau (như Media Library 3 cột: *Thư mục | Danh sách tệp | Chi tiết tệp*):

1. **Cố định chiều cao Viewport:** Khai báo `definePage({ meta: { layoutWrapperClasses: 'layout-content-height-fixed' } })`.
2. **Hàng cột chạm liền nhau (`no-gutters`):**
   - Dùng `<VRow class="flex-grow-1" align="stretch" no-gutters>`.
   - Chỉ đặt bóng đổ (elevation) ở khung bao ngoài cùng, không đặt shadow riêng cho từng cột con.
   - Ranh giới giữa 2 cột chỉ giữ **1 đường viền duy nhất** (cột kế tiếp bỏ `border-inline-start`), các góc tiếp giáp dùng `rounded-0`.
3. **Thanh cuộn `PerfectScrollbar`:**
   - Chỉ vùng danh sách item ở giữa mới được cuộn; thanh tìm kiếm/bộ lọc và phân trang phải đứng yên bên ngoài vùng cuộn.
   - Luôn cấu hình `:options="{ wheelPropagation: false, suppressScrollX: true }"` và gọi `ps.update()` bên trong `nextTick()` sau khi thay đổi bộ lọc/trang.
   - Ở màn hình nhỏ (`< 960px`), trả chiều cao về `auto` để cuộn tự nhiên theo trang, tránh kẹt cuộn lồng nhau trên mobile.

### 5.1. Mẫu khung chuẩn: `VLayout` + `VMain` + `VCard flat` (theo trang Email)

Đây là **mẫu khung chuẩn** cho mọi trang nhiều vùng cố định viewport (Media Library, Email, Chat, File Manager…). Tham chiếu trực tiếp `resources/js/pages/apps/email/index.vue` và `Modules/Media/resources/js/pages/media/index.vue`.

**Điểm then chốt:** khung ngoài là `VLayout` nhận **1 bóng duy nhất** qua `mixins.elevation(vuetify.$card-elevation)`; `VMain` > `VCard flat h-100 d-flex flex-column` là vùng nội dung (KHÔNG prop elevation trên card con). Bên trong card chia cột bằng **`VRow no-gutters` + `VCol` (hệ col-md-*)** — mỗi `VCol` `d-flex flex-column` + `min-block-size:0` + `overflow:hidden` để `PerfectScrollbar` bên trong bound được chiều cao; toolbar/action bar/`TablePagination` là flex-item tĩnh (đứng yên), chỉ vùng `PerfectScrollbar` có `flex:1 1 0` cuộn.

**Hai cách chia cột — chọn theo nhu cầu:**
- **`VCol` (grid `col-md-*`)** — khi muốn tỷ lệ cột chuẩn (`md="2"/"8"/"2"`) và tự xếp dọc ở mobile (`cols="12"`). Dùng cho sidebar nội dung cố định như trang Media.
- **`VNavigationDrawer` (`absolute touchless`, `:temporary="mdAndDown"`)** — khi sidebar cần **trượt đè** trên mobile (giống Email/Chat). Drawer là flex-item của `VLayout` nên chiều cao tự bound, không cần `min-block-size` thủ công.

```vue
<template>
  <VLayout class="media-app-layout" style="min-block-size: 100%; z-index: 0">
    <VMain>
      <VCard flat class="media-content h-100 d-flex flex-column">
        <VRow no-gutters class="flex-grow-1" style="min-block-size: 0">
          <!-- Cột trái: điều hướng (col-md-2) — cuộn toàn cột -->
          <VCol cols="12" md="2" class="border-e d-flex flex-column media-col">
            <PerfectScrollbar :options="{ wheelPropagation: false, suppressScrollX: true }" class="media-scroll pa-5">
              …điều hướng…
            </PerfectScrollbar>
          </VCol>

          <!-- Cột giữa: lưới (col-md-8) — toolbar + footer đứng yên -->
          <VCol cols="12" md="8" class="d-flex flex-column media-col">
            <div class="pa-4">…toolbar…</div>
            <VDivider />
            <PerfectScrollbar :options="{ wheelPropagation: false, suppressScrollX: true }" class="media-grid-scroll pa-5">
              …lưới item…
            </PerfectScrollbar>
            <VDivider />
            <div class="pa-4">…action bar…</div>
            <TablePagination v-model:page="page" :items-per-page="n" :total-items="total" />
          </VCol>

          <!-- Cột phải: chi tiết (col-md-2) — cuộn toàn cột -->
          <VCol cols="12" md="2" class="border-s d-flex flex-column media-col">
            <PerfectScrollbar :options="{ wheelPropagation: false, suppressScrollX: true }" class="media-scroll pa-5">
              …chi tiết…
            </PerfectScrollbar>
          </VCol>
        </VRow>
      </VCard>
    </VMain>
  </VLayout>
</template>
```

**Script setup (tối thiểu):**
```js
import { PerfectScrollbar } from 'vue3-perfect-scrollbar'

definePage({ meta: { layout: 'default', layoutWrapperClasses: 'layout-content-height-fixed' } })
// Với biến thể VNavigationDrawer thêm: `const { mdAndDown } = useDisplay()` + ref isXSidebarOpen.
```

**Style bắt buộc (SCSS — đổ bóng/bo góc theo biến chuẩn Vuexy):**
```scss
@use "@styles/variables/vuetify";
@use "@core-scss/base/mixins";

/* Khung ngoài: 1 bóng + bo góc duy nhất (giống .email-app-layout). */
.media-app-layout {
  border-radius: vuetify.$card-border-radius;
  @include mixins.elevation(vuetify.$card-elevation);
}

/* Card nội dung: flat + bo góc mép tiếp giáp = 0. */
.media-content {
  border-end-start-radius: 0;
  border-start-start-radius: 0;
  border-end-end-radius: 0;
}

/* Mỗi VCol: flex-column + min-height:0 + overflow:hidden để vùng cuộn bound. */
.media-col { min-block-size: 0; overflow: hidden; }

/* Vùng cuộn co giãn duy nhất của cột chính. */
.media-grid-scroll { flex: 1 1 0; min-block-size: 0; }
.media-scroll      { block-size: 100%; min-block-size: 0; }
```

#### Quy tắc áp dụng (bắt buộc)
- **Đổ bóng:** đặt `mixins.elevation(vuetify.$card-elevation)` trên `VLayout` — KHÔNG `elevation` prop trên VCard con (con dùng `flat`), KHÔNG `box-shadow` thủ công.
- **Bo góc:** `vuetify.$card-border-radius` trên layout; card con đặt `border-*-radius: 0` ở mép tiếp giáp.
- **Chia cột bằng grid chuẩn `VRow no-gutters` + `VCol` (`cols`/`md`)** — KHÔNG tự dựng flex `flex-basis`/`width %` thủ công; `VCol` cho tỷ lệ chuẩn + tự xếp dọc ở `cols="12"`.
- **Bound chiều cao cột:** mỗi `VCol` cần `d-flex flex-column` + `min-block-size:0` + `overflow:hidden`; nếu thiếu, nội dung đẩy cột vượt chiều cao hàng -> footer/action bar bị tràn/ẩn.
- **Drawer (tuỳ chọn):** nếu sidebar cần trượt đè mobile, dùng `VNavigationDrawer absolute touchless :temporary="mdAndDown"` thay cho `VCol` — nó là flex-item của `VLayout` nên chiều cao tự bound.
- **Vùng cuộn:** là `PerfectScrollbar` (`flex: 1 1 0; min-block-size: 0` ở cột chính, `block-size: 100%` ở cột cuộn toàn phần); toolbar/action bar/`TablePagination` là flex-item tĩnh (đứng yên, có `VDivider` ngăn).
- **Không cuộn trang:** toàn trang fixed-height; chỉ vùng cuộn trong mỗi cột được cuộn.

#### Lưới item vuông (tuỳ chọn, trang Media)
- `grid-template-columns: repeat(N,1fr)` + breakpoint giảm cột khi co màn hình.
- Ô thumbnail vuông: `aspect-ratio: 1` trên khung, `VImg aspect-ratio="1"`, fallback `block-size:100%`.
- Checkbox/menu đặt `position:absolute` phủ lên góc ảnh (`inset-block-start`/`inset-inline-*`) thay vì hàng riêng — card gọn, ảnh là chủ đạo.
- `itemsPerPage` chọn là bội số của số cột để hàng cuối đều.


### 5.2. Chuẩn Giao tiếp Đa Vùng & Quản lý State bằng Pinia (Bắt buộc)

Với các trang tổng hợp nhiều vùng/cột tách file (ví dụ `pages/index.vue` ghép `NavSidebar` | `MainGrid` | `DetailSidebar`, hoặc `OmniChatWorkspace`), các `views/` giao tiếp với nhau và với `pages/` thông qua **Pinia Store làm trung gian (Single Source of Truth)** thay vì truyền hàng loạt `props`/`emits` qua trang cha.

```mermaid
flowchart LR
    LeftView["views/*NavSidebar.vue\n(Smart View)"] -->|"Gọi Action:\nsetQuickFilter / toggleFolder"| Store["Pinia Store\n(stores/*.js)\nState + Getters + Actions"]
    Store -->|"Reactive State / Getters"| LeftView
    Store -->|"Reactive State / Getters"| Page["pages/*.vue\n(Shell & Layout)"]
    Store -->|"Reactive State / Getters"| CenterView["views/*Main/Grid.vue"]
    Store -->|"Reactive State / Getters"| RightView["views/*DetailSidebar.vue"]
    CenterView -->|"Gọi Action:\nselectItem / setPage"| Store
    RightView -->|"Gọi Action:\nupdate / remove"| Store
    Store <-->|"HTTP Envelope"| Api["services/*Api.js"]
```

#### 1) Ranh giới đặt State (Pinia vs Composable vs Local `ref`)

| Loại state | Đặt ở đâu | Quy tắc áp dụng |
| :--- | :--- | :--- |
| **Shared state** (từ 2 vùng/cột trở lên cùng đọc hoặc tác động) | **Pinia Store** (`stores/<domain>.js`) | `filters`, `pagination`, `items`, `stats`, cây danh mục, item đang chọn, tab điều hướng chung. |
| **Workflow logic phức tạp / dùng lại** (polling job, upload queue, draft form) | **Composable** (`composables/use*.js`) | Gom `watch`, timer, validation tái sử dụng; đọc/ghi dữ liệu chung qua Store. |
| **UI nội bộ của đúng 1 khối** (khối khác không cần biết) | **Local `ref` trong View/Component** | Trạng thái đóng/mở nhánh cây (`expandedFolders`), `isDragging`, `scrollRef`, dialog con cục bộ. |

#### 2) Năm quy tắc bắt buộc khi triển khai
1. **Single Source of Truth — Cấm tạo `ref()` bản sao:** Nếu Store đã giữ `filters.folder`, `filters.quick` hoặc danh sách `items`, thì `pages/` và `views/` **tuyệt đối không** tạo thêm `activeFolder = ref('')` hay `localItems = ref([])` để đồng bộ tay qua lại. Mọi cột đọc trực tiếp từ `store` (hoặc `storeToRefs(store)` / getter của Store).
2. **Phân vai rõ `pages/` → `views/` → `components/`:**
   - **`pages/*.vue`:** Chỉ khai báo `definePage(...)`, khởi tạo dữ liệu ban đầu và ghép layout các cột. Không đóng vai "trạm trung chuyển" props/emits giữa cột trái và cột phải.
   - **`views/*.vue` (Smart Views):** Được phép gọi thẳng `use<Domain>Store()` để đọc state/getter và dispatch action.
   - **`components/*.vue` (Reusable UI):** Giữ dạng thuần `props` + `emits` (như item đệ quy, dialog xác nhận chung, picker nhúng ở nhiều module) để tái sử dụng độc lập khỏi ngữ cảnh trang.
3. **Luồng một chiều qua Actions & Getters:** Không gán trực tiếp `store.filters.x = ...` rải rác trong template. Mọi thay đổi state dùng chung đi qua **Store Action** (ví dụ `setQuickFilter(id)`, `toggleFolderFilter(id)`) để gom side-effect về một chỗ (`page = 1`, `refresh()`). Các side-effect cục bộ tại cột khác (như bỏ chọn checkbox `selectedIds`) dùng `watch` bám theo getter trên Store.
4. **Cô lập ngữ cảnh khi 1 Store dùng chung cho Trang chính & Dialog nhúng:** Nếu một Store (như `useMediaAssetStore`) được dùng cả ở trang quản lý chính lẫn dialog picker tại module khác, trang chính phải reset/khởi tạo lại bộ lọc sạch trong `onMounted`, hoặc tách state filter riêng cho từng ngữ cảnh trong Store (dùng chung layer `services/*Api.js`) để không bị rò rỉ bộ lọc chéo màn hình.
5. **Tên định danh duy nhất cho Auto-Import (`vite.config.js`):** Vì `unplugin-vue-components` và `unplugin-auto-import` quét phẳng toàn bộ `Modules/*/resources/js/{components,views,composables,stores,utils}`, mọi file `.vue`, composable `use*` và store phải có **tiền tố tên module/domain** (VD: `MediaNavSidebar.vue`, `useMediaAssetStore`, `OmniChatMediaTab.vue`), tránh đặt tên chung chung (`Sidebar.vue`, `useList.js`) gây đụng tên trong `components.d.ts` và `auto-imports.d.ts`.

---

## 6. Kiến trúc Backend Laravel & Chuẩn API Response

### 6.1. Luồng xử lý Request
```text
Route (routes/api.php)
  → Middleware (auth:sanctum, account.active, permission:...,admin)
  → FormRequest (XCreateRequest / XUpdateRequest - chặn enum & kiểu dữ liệu ở cổng HTTP)
  → Controller (Chỉ điều phối HTTP, không chứa logic nghiệp vụ dài)
  → Action / Service (Chứa business logic, quản lý DB::transaction & lockForUpdate)
  → Repository / Model (Eloquent scopes, relations, casts)
  → JsonResource & BaseResponse
```

### 6.2. Chuẩn Envelope JSON (`BaseResponse`)
Tất cả API trả về một cấu trúc JSON đồng nhất duy nhất để Frontend Service dễ dàng xử lý:

```json
{
  "success": true,
  "message": "Cập nhật thành công",
  "data": {
    "items": [],
    "itemsLength": 0
  },
  "errors": [],
  "meta": {
    "pagination": {
      "current_page": 1,
      "per_page": 15,
      "total": 0
    }
  }
}
```
- **Với bảng `VDataTableServer`:** Sử dụng `BaseResponse::dataTable($paginator)` trả về `data.items` và `data.itemsLength`.
- **Chống ghi đè đồng thời (Optimistic Locking):** Với các bản ghi quan trọng (Settings, Roles, Nội dung biên tập), gửi kèm `expected_version` (hoặc `version`) và trả về `HTTP 409 Conflict` nếu dữ liệu đã bị người khác sửa trước đó.
- **Tác vụ nặng / AI / Xử lý ZIP:** Luôn đẩy vào Queue, trả về `HTTP 202 Accepted` kèm Tracker ID/UUID để Frontend polling trạng thái.

### 6.3. Tái sử dụng Hệ thống Đa hình (Polymorphic Foundation)
Khi xây dựng project mới có nhiều loại tài nguyên (Bài viết, Sản phẩm, Template, Dự án...):
- **Slug tập trung:** Dùng chung 1 bảng `slugable` + trait `HasSlug` + `SlugService` (giữ `is_primary = true` cho slug hiện hành, giữ slug cũ `is_primary = false` để tự động Redirect 301 bảo toàn SEO).
- **Danh mục & Thẻ tập trung:** Dùng chung bảng `categories`, `tags` và nối qua bảng trung gian đa hình `categorizables`, `taggables` bằng trait `HasTaxonomy`. Không tạo cột `category_id` rời rạc trên từng bảng.
- **Quản lý Media tập trung:** Dùng bảng `media_assets` + `media_asset_usages` kèm trait `HasMediaAssets` để kiểm soát tập trung việc đính kèm ảnh/file, quét mã độc, tạo ảnh thu nhỏ và tránh xóa nhầm file đang được sử dụng.

---

## 7. Chuẩn Comment Bắt buộc cho Developer và AI Agent

Đây là quy định bắt buộc của repository. Mọi developer, code reviewer và AI agent phải đọc và tuân thủ trước khi tạo hoặc chỉnh sửa code.

### 7.1. Phạm vi áp dụng (Backend PHP)

- Mỗi class phải có comment mô tả ở ngay phía trên khai báo class.
- Mỗi method/function nằm trong class phải có comment mô tả ở ngay phía trên method.
- Comment phải mô tả đúng behavior hiện tại của code, không mô tả ý định chưa triển khai.
- Khi thay đổi input, output, side effect, exception hoặc transaction boundary, phải cập nhật comment trong cùng pull request.
- Không được xóa comment chỉ để làm diff ngắn hơn.
- Comment của method phải ghi rõ nếu method yêu cầu transaction, lock, authenticated user, policy hoặc quyền cụ thể.
- Comment không thay thế type declaration, Form Request, Policy, test hoặc validation.

### 7.2. Template Comment Chuẩn cho PHP (Class & Method)

Class và method phải dùng block comment theo cấu trúc sau. Có thể thay nội dung bên trong cho đúng class/method, nhưng không được bỏ các nhóm thông tin chính:

```php
/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tăng state_revision của bàn để đánh dấu projection vừa thay đổi
 * =====================================================================
 *
 * Action phụ trợ được gọi ở cuối mọi transaction nghiệp vụ POS (thêm món, thanh
 * toán, mở bàn, phiếu bếp...) để mỗi lần thay đổi dữ liệu bàn phát ra một
 * revision tăng dần. Event PosStateChanged phát sau commit chỉ cần mang revision
 * này, giúp client biết chính xác trạng thái nào đã được lưu thành công.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(DiningTable $lockedTable): tăng state_revision lên 1 và trả giá trị mới
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : DiningTable đã giữ khóa ghi (lockForUpdate) truyền vào handle() trong transaction của caller
 * - OUTPUT: handle() trả int state_revision mới (refresh từ DB); side effect: UPDATE cột state_revision
 *           của dining_tables; throw ModelNotFoundException không xảy ra ở đây (bàn phải tồn tại sẵn)
 * =====================================================================
 */
final class IncrementDiningTableRevisionAction
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tăng state_revision của bàn đã được khóa ghi
     * =====================================================================
     *
     * INPUT:
     * - $lockedTable: DiningTable đã được lockForUpdate() trong transaction của caller
     *
     * OUTPUT:
     * - int: state_revision mới sau khi refresh từ database
     *
     * SIDE EFFECT:
     * - UPDATE state_revision của dining_tables
     *
     * EXCEPTION/TRANSACTION:
     * - Không tự mở transaction; caller chịu trách nhiệm transaction và lock
     * =====================================================================
     */
    public function handle(DiningTable $lockedTable): int
    {
        // implementation
    }
}
```

### 7.3. Quy tắc viết Comment chi tiết

- `CHỨC NĂNG FILE` mô tả trách nhiệm chính của file/class trong một câu.
- Phần mô tả class phải giải thích context nghiệp vụ, nơi class được gọi và lý do tồn tại.
- `CÁC HÀM/METHOD TRONG FILE` phải liệt kê toàn bộ public method, protected method và private method quan trọng.
- Comment method phải ghi `INPUT`, `OUTPUT`, `SIDE EFFECT` và `EXCEPTION/TRANSACTION` khi có liên quan.
- **Với query/list method:** ghi rõ filter, sort, pagination và quan hệ được eager load.
- **Với action/mutation:** ghi rõ transaction boundary, lock, event/job được phát và dữ liệu bị thay đổi.
- **Với upload/download:** ghi rõ disk, collection, authorization, temporary URL và rate limit.
- **Với OAuth/authentication:** ghi rõ guard, provider, session và identity linking rule.
- Không đưa secret, access token, password hoặc dữ liệu cá nhân thật vào comment.
- Nếu method quá đơn giản nhưng vẫn là method của class, vẫn phải có comment ngắn theo cùng cấu trúc.

### 7.4. Cấu trúc Comment Bắt buộc cho Frontend (Vue SFC & JS)

#### a) Đầu file `.vue`
Mọi file `.vue` mới hoặc được chỉnh sửa phải có block comment ở đầu file, đặt trước `<script setup>` hoặc `<template>`. Comment viết bằng tiếng Việt và giữ đủ cấu trúc sau:

```vue
<!--
  =====================================================================
  CHỨC NĂNG FILE: <trách nhiệm chính của component/page>
  =====================================================================

  <Mô tả context nghiệp vụ, nơi component được sử dụng và lý do tồn tại>

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadData(): <chức năng>
  - visibleItems: <computed data>
  - watcher route.params.id: <side effect khi route thay đổi>

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props, route params, store hoặc API data
  - OUTPUT: UI render, emitted events, navigation và side effect
  =====================================================================
-->
<script setup>
```

#### b) Hàm nghiệp vụ trong `<script setup>`, Service, Store hoặc Composable (`.js`)
Các hàm nghiệp vụ cục bộ hoặc hàm export trong `.vue` / `.js` phải có block comment ngay phía trên khai báo:

```js
/**
 * =====================================================================
 * CHỨC NĂNG: Gửi yêu cầu lưu dữ liệu form và đồng bộ danh sách bên ngoài
 * =====================================================================
 *
 * INPUT:
 * - formPayload (Object): dữ liệu đã qua kiểm tra validation trên UI
 *
 * OUTPUT:
 * - Promise<void>: đóng dialog và emit sự kiện 'saved' khi API thành công
 *
 * SIDE EFFECT:
 * - Gọi POST /api/admin/items, bật/tắt trạng thái saving, hiển thị thông báo lỗi nếu thất bại
 *
 * EXCEPTION:
 * - Lỗi 422/409/500 được bắt trong khối catch và gán vào errorMessage
 * =====================================================================
 */
async function submitForm(formPayload) {
  // implementation
}
```

#### c) Quy tắc áp dụng cho Vue & JS:
- Liệt kê props/emits, hàm, computed và watcher quan trọng; nếu không có thì ghi rõ `Không có`.
- Hàm nghiệp vụ cục bộ phải có comment gần khai báo, ghi rõ `INPUT`, `OUTPUT`, `SIDE EFFECT` và `EXCEPTION` khi có liên quan.
- Không cần comment riêng cho import, ref hoặc phép gán hiển nhiên; comment phải giải thích behavior thay vì lặp lại cú pháp.
- Không ghi secret, access token, password hoặc dữ liệu cá nhân thật trong comment.
- File Vue cũ chỉ bắt buộc chuẩn hóa khi task có chỉnh sửa file đó; không mass-edit ngoài phạm vi task.

### 7.5. Quy tắc Bắt buộc cho AI Agent

AI agent chỉ được tạo hoặc sửa class/method/component sau khi:
1. Đọc phần comment đầu file hiện tại.
2. Giữ nguyên cấu trúc comment và cập nhật nội dung nếu behavior thay đổi.
3. Thêm comment cho class/method/hàm mới trước khi viết implementation.
4. Kiểm tra `INPUT/OUTPUT`, side effect, exception và transaction có khớp code thực tế.
5. Báo trong review nếu file cũ chưa có comment chuẩn và task có chạm vào file đó.

> **Definition of Done:** Pull request hoặc task thiếu comment bắt buộc hoặc comment không còn khớp behavior thực tế sẽ không đạt Definition of Done.

---

## 8. Checklist Khởi tạo Nhanh cho Project Mới

Khi bắt đầu dựng project mới từ Vuexy + Laravel, bạn chỉ cần copy sang các thành phần hạt nhân sau:
- [ ] Copy `resources/js/components/dialogs/AppDialogLayout.vue` và `@core/components/DialogCloseBtn.vue`.
- [ ] Copy bộ form wrappers trong `../../resources/js/@core/components/app-form-elements` (`AppTextField`, `AppSelect`, `AppTextarea`, `AppDateTimePicker`, `AppCombobox`).
- [ ] Copy `app/Http/Responses/BaseResponse.php` và đăng ký exception rendering trong `../../bootstrap/app.php`.
- [ ] Copy `../../resources/js/utils/api.js` (cấu hình `$api` tự động gắn Bearer token và xử lý lỗi 401/422/409).
- [ ] Đặt file kiến trúc này vào `docs/architecture/DEVELOPMENT_GUIDELINES.md` của project mới để làm quy chuẩn chung ngay từ ngày đầu tiên.
