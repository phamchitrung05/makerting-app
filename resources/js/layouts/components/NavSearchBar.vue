<script setup>
import Shepherd from 'shepherd.js'
import navItems from '@/navigation/vertical'
import { useConfigStore } from '@core/stores/config'

defineOptions({
  inheritAttrs: false,
})

const configStore = useConfigStore()
const isAppSearchBarVisible = ref(false)
const isLoading = ref(false)

const suggestionGroups = [
  {
    title: 'Omni Inbox & AI',
    content: [
      {
        icon: 'tabler-messages',
        title: 'Inbox Chat',
        url: { name: 'admin-omni-inbox-chat' },
      },
      {
        icon: 'tabler-plug-connected',
        title: 'Kênh kết nối',
        url: { name: 'admin-omni-inbox-channels' },
      },
      {
        icon: 'tabler-robot',
        title: 'AI Agents',
        url: { name: 'admin-ai-agent-studio-agents-list' },
      },
      {
        icon: 'tabler-sparkles',
        title: 'Cài đặt Omni Inbox',
        url: { name: 'admin-settings-omni-inbox' },
      },
    ],
  },
  {
    title: 'Nội dung & Hệ thống',
    content: [
      {
        icon: 'tabler-article',
        title: 'Bài viết Blog',
        url: { name: 'admin-blog-posts' },
      },
      {
        icon: 'tabler-photo',
        title: 'Thư viện Media',
        url: { name: 'admin-media' },
      },
      {
        icon: 'tabler-users',
        title: 'Vai trò & Quyền',
        url: { name: 'admin-identity-roles-list' },
      },
      {
        icon: 'tabler-settings',
        title: 'Cài đặt chung',
        url: { name: 'admin-settings-general' },
      },
    ],
  },
]

const noDataSuggestions = [
  {
    title: 'Inbox Chat',
    icon: 'tabler-messages',
    url: { name: 'admin-omni-inbox-chat' },
  },
  {
    title: 'Kênh kết nối',
    icon: 'tabler-plug-connected',
    url: { name: 'admin-omni-inbox-channels' },
  },
  {
    title: 'Cài đặt chung',
    icon: 'tabler-settings',
    url: { name: 'admin-settings-general' },
  },
]

const searchQuery = ref('')
const router = useRouter()
const searchResult = ref([])

const flattenNavItems = items => {
  const flat = []
  let currentGroup = 'Hệ thống'

  for (const item of items) {
    if ('heading' in item) {
      currentGroup = item.heading
      continue
    }

    if (Array.isArray(item.children)) {
      const groupName = item.title || currentGroup
      for (const child of item.children) {
        if (child.to) {
          flat.push({
            group: groupName,
            title: child.title,
            icon: child.icon?.icon || item.icon?.icon || 'tabler-circle-dot',
            url: typeof child.to === 'string' ? { name: child.to } : child.to,
          })
        }
      }
    } else if (item.to) {
      flat.push({
        group: currentGroup,
        title: item.title,
        icon: item.icon?.icon || 'tabler-circle-dot',
        url: typeof item.to === 'string' ? { name: item.to } : item.to,
      })
    }
  }

  return flat
}

const searchableNavItems = computed(() => flattenNavItems(navItems))

const fetchResults = () => {
  const q = searchQuery.value.trim().toLowerCase()
  if (!q) {
    searchResult.value = []

    return
  }

  const matched = searchableNavItems.value.filter(entry =>
    entry.title.toLowerCase().includes(q) || entry.group.toLowerCase().includes(q),
  )

  const grouped = new Map()
  for (const item of matched) {
    if (!grouped.has(item.group))
      grouped.set(item.group, [])

    grouped.get(item.group).push({
      title: item.title,
      icon: item.icon,
      url: item.url,
    })
  }

  searchResult.value = Array.from(grouped.entries()).map(([title, children]) => ({
    title,
    children,
  }))
}

watch(searchQuery, fetchResults)

const closeSearchBar = () => {
  isAppSearchBarVisible.value = false
  searchQuery.value = ''
}

const redirectToSuggestedPage = selected => {
  router.push(selected.url)
  closeSearchBar()
}

const LazyAppBarSearch = defineAsyncComponent(() => import('@core/components/AppBarSearch.vue'))
</script>

<template>
  <div
    class="d-flex align-center cursor-pointer"
    v-bind="$attrs"
    style="user-select: none;"
    @click="isAppSearchBarVisible = !isAppSearchBarVisible"
  >
    <IconBtn @click="Shepherd.activeTour?.cancel()">
      <VIcon icon="tabler-search" />
    </IconBtn>

    <span
      v-if="configStore.appContentLayoutNav === 'vertical'"
      class="d-none d-md-flex align-center text-disabled ms-2"
      @click="Shepherd.activeTour?.cancel()"
    >
      <span class="me-2">Tìm nhanh</span>
      <span class="meta-key">&#8984;K</span>
    </span>
  </div>

  <LazyAppBarSearch
    v-model:is-dialog-visible="isAppSearchBarVisible"
    :search-results="searchResult"
    :is-loading="isLoading"
    @search="searchQuery = $event"
  >
    <template #suggestions>
      <VCardText class="app-bar-search-suggestions pa-12">
        <VRow v-if="suggestionGroups">
          <VCol
            v-for="suggestion in suggestionGroups"
            :key="suggestion.title"
            cols="12"
            sm="6"
          >
            <p
              class="custom-letter-spacing text-disabled text-uppercase py-2 px-4 mb-0"
              style="font-size: 0.75rem; line-height: 0.875rem;"
            >
              {{ suggestion.title }}
            </p>
            <VList class="card-list">
              <VListItem
                v-for="item in suggestion.content"
                :key="item.title"
                class="app-bar-search-suggestion mx-4 mt-2"
                @click="redirectToSuggestedPage(item)"
              >
                <VListItemTitle>{{ item.title }}</VListItemTitle>
                <template #prepend>
                  <VIcon
                    :icon="item.icon"
                    size="20"
                    class="me-n1"
                  />
                </template>
              </VListItem>
            </VList>
          </VCol>
        </VRow>
      </VCardText>
    </template>

    <template #noDataSuggestion>
      <div class="mt-9">
        <span class="d-flex justify-center text-disabled mb-2">Gợi ý truy cập</span>
        <h6
          v-for="suggestion in noDataSuggestions"
          :key="suggestion.title"
          class="app-bar-search-suggestion text-h6 font-weight-regular cursor-pointer py-2 px-4"
          @click="redirectToSuggestedPage(suggestion)"
        >
          <VIcon
            size="20"
            :icon="suggestion.icon"
            class="me-2"
          />
          <span>{{ suggestion.title }}</span>
        </h6>
      </div>
    </template>

    <template #searchResult="{ item }">
      <VListSubheader class="text-disabled custom-letter-spacing font-weight-regular ps-4">
        {{ item.title }}
      </VListSubheader>
      <VListItem
        v-for="list in item.children"
        :key="list.title"
        :to="list.url"
        @click="closeSearchBar"
      >
        <template #prepend>
          <VIcon
            size="20"
            :icon="list.icon"
            class="me-n1"
          />
        </template>
        <template #append>
          <VIcon
            size="20"
            icon="tabler-corner-down-left"
            class="enter-icon flip-in-rtl"
          />
        </template>
        <VListItemTitle>
          {{ list.title }}
        </VListItemTitle>
      </VListItem>
    </template>
  </LazyAppBarSearch>
</template>

<style lang="scss">
@use "@styles/variables/vuetify.scss";

.meta-key {
  border: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  block-size: 1.5625rem;
  font-size: 0.8125rem;
  line-height: 1.3125rem;
  padding-block: 0.125rem;
  padding-inline: 0.25rem;
}

.app-bar-search-dialog {
  .custom-letter-spacing {
    letter-spacing: 0.8px;
  }

  .card-list {
    --v-card-list-gap: 8px;
  }
}
</style>
