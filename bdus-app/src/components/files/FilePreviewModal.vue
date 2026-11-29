<template>
  <AModal
    :open="open"
    :title="file ? `${file.filename}.${file.ext}` : ''"
    width="calc(100vw - 32px)"
    :style="{ top: '16px' }"
    wrap-class-name="file-preview-modal"
    :footer="nav ? undefined : null"
    @update:open="v => emit('update:open', v)"
  >
    <!-- Previous / Next across every file the list matches, not just this page -->
    <template v-if="nav" #footer>
      <div class="preview-nav">
        <AButton size="small" :disabled="!nav.prev" :title="t('file_nav_prev')" @click="emit('prev')">
          <template #icon><LeftOutlined /></template>
        </AButton>
        <span class="preview-nav-pos">{{ t('record_nav_position', { n: nav.index + 1, total: nav.total + (truncated ? '+' : '') }) }}</span>
        <AButton size="small" :disabled="!nav.next" :title="t('file_nav_next')" @click="emit('next')">
          <template #icon><RightOutlined /></template>
        </AButton>
      </div>
    </template>
    <template v-if="file">
      <img v-if="file.is_image" :src="url" :alt="file.filename" class="file-preview-img" />
      <iframe v-else :src="url" class="file-preview-frame" />
    </template>
  </AModal>
</template>

<script setup>
import { computed, onMounted, onUnmounted } from 'vue'
import { Modal as AModal, Button as AButton } from 'ant-design-vue'
import { LeftOutlined, RightOutlined } from '@ant-design/icons-vue'
import { apiUrl } from '@/api'
import { useI18n } from '@/i18n'
import { originalPath } from '@/utils/filePaths'

const props = defineProps({
  open:      { type: Boolean, default: false },
  file:      { type: Object,  default: null },   // { uuid, ext, filename, is_image }
  nav:       { type: Object,  default: null },   // { index, total, prev, next } or null
  truncated: { type: Boolean, default: false },
})
const emit = defineEmits(['update:open', 'prev', 'next'])
const { t } = useI18n()

const url = computed(() => {
  const path = props.file ? originalPath(props.file) : null
  return path ? apiUrl(path) : ''
})

// ← / → while the preview is open (not while typing in a field).
function onKey(e) {
  if (!props.open) return
  // Ant only hears Esc while focus is inside the modal; a Previous/Next button
  // that just became disabled (first/last file) drops focus to <body>.
  if (e.key === 'Escape') { emit('update:open', false); return }
  if (!props.nav) return
  if (e.metaKey || e.ctrlKey || e.altKey || e.shiftKey) return
  if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return
  const el = e.target
  if (el instanceof Element && el.closest('input, textarea, select, [contenteditable="true"]')) return
  e.preventDefault()
  emit(e.key === 'ArrowLeft' ? 'prev' : 'next')
}
onMounted(() => window.addEventListener('keydown', onKey))
onUnmounted(() => window.removeEventListener('keydown', onKey))
</script>

<style scoped>
.preview-nav { display: flex; justify-content: center; align-items: center; gap: 10px; }
.preview-nav-pos { font-size: 12px; color: var(--ant-color-text-secondary, #666); font-variant-numeric: tabular-nums; }
</style>

<!-- Not scoped: the modal is teleported to <body>, outside this component. -->
<style>
/* The preview always opens (almost) full screen; the body takes whatever is
   left after the header/footer, so a tall image can never push the footer
   off-screen and the image fits the space instead of a guessed vh. */
.file-preview-modal .ant-modal { max-width: none; margin: 0 auto; padding-bottom: 0; }
.file-preview-modal .ant-modal-content { display: flex; flex-direction: column; height: calc(100vh - 32px); }
.file-preview-modal .ant-modal-body {
  flex: 1; min-height: 0; padding: 0; overflow: hidden;
  display: flex; justify-content: center; align-items: center;
}
/* Shrinks to fit, never enlarges: a small image keeps its natural size. */
.file-preview-modal .file-preview-img { display: block; max-width: 100%; max-height: 100%; object-fit: contain; }
.file-preview-modal .file-preview-frame { display: block; width: 100%; height: 100%; border: none; }
</style>
