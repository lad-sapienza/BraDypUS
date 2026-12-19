<template>
  <fieldset v-if="drawings.length || older.length" class="record-section">
    <legend class="record-section-title">LAP</legend>

    <div v-if="drawings.length" class="lap-bar">
      <label>{{ t('lap_drawing_scale') }}</label>
      <ASelect v-model:value="scale" :options="scales" class="lap-scale" />
      <template v-if="hasPhotos">
        <ASwitch v-model:checked="withPhoto" size="small" />
        <span>{{ t('lap_drawing_with_photo') }}</span>
      </template>
    </div>

    <div class="lap-list">
      <figure v-for="d in drawings" :key="d.id" class="lap-drawing">
        <!-- A click opens it full screen, as the images of the record -->
        <AImage v-if="images[d.id]" :src="images[d.id]" :alt="d.caption" root-class-name="lap-image" />
        <ASpin v-else-if="!errors[d.id]" />
        <AAlert v-else type="warning" :message="t(errors[d.id])" show-icon />
        <figcaption>
          <strong>{{ d.caption }}</strong>
          <dl>
            <template v-for="f in facts(d)" :key="f.label">
              <dt>{{ f.label }}</dt>
              <dd>{{ f.value }}</dd>
            </template>
          </dl>
          <AButton size="small" :disabled="!images[d.id]" :loading="downloading === d.id" @click="download(d)">{{ t('lap_drawing_download') }}</AButton>
        </figcaption>
      </figure>
    </div>

    <!-- Replaced by a later drawing of the same piece: kept, not lost -->
    <details v-if="older.length" class="lap-older">
      <summary>{{ t('lap_older', older.length) }}</summary>
      <ul>
        <li v-for="d in older" :key="d.id">
          <strong>{{ d.lap_id }}</strong>
          · {{ t('lap_fact_drawn') }} {{ d.date_created }} · {{ t('lap_superseded_by', d.superseded_by) }}
          <AButton size="small" type="link" :loading="downloading === d.id" @click="download(d)">{{ t('lap_drawing_download') }}</AButton>
        </li>
      </ul>
    </details>
  </fieldset>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Alert as AAlert, Button as AButton, Image as AImage, Select as ASelect, Spin as ASpin, Switch as ASwitch } from 'ant-design-vue'
import { api } from '@/api'
import { useI18n } from '@/i18n'
import { useToast } from '@/composables/useNotify'

const props = defineProps({
  tb:       { type: String, required: true },
  recordId: { type: [String, Number], required: true },
})
const { t } = useI18n()
const toast = useToast()

const drawings  = ref([])
const older     = ref([])
const images    = ref({})
const errors    = ref({})
const scale     = ref(1)
const withPhoto = ref(true)
const scales    = [1, 2, 3].map(n => ({ value: n, label: `1:${n}` }))
const hasPhotos = computed(() => drawings.value.some(d => d.photos > 0))

// A slower, older request must not overwrite the answer to a newer one.
let run = 0

function path(d, extra = '') {
  return `/api/lap/${props.tb}/drawing/${d.id}?photo=${withPhoto.value ? 1 : 0}&scale=${scale.value}${extra}`
}

function forget() {
  Object.values(images.value).forEach(url => URL.revokeObjectURL(url))
  images.value = {}
  errors.value = {}
}

// Fitted to the box, but drawn for the chosen scale: lines and labels keep their size on paper.
async function draw() {
  const mine = ++run
  forget()
  for (const d of drawings.value) {
    try {
      const blob = await api.getBlob(path(d))
      if (mine !== run) return
      images.value[d.id] = URL.createObjectURL(blob)
    } catch (e) {
      if (mine !== run) return
      errors.value[d.id] = e.message
    }
  }
}

async function load() {
  run++
  forget()
  drawings.value = []
  older.value = []
  const res = await api.get(`/api/lap/${props.tb}/record/${props.recordId}`)
  if (res.status !== 'success') return
  drawings.value = res.drawings
  older.value = res.older ?? []
  await draw()
}

// What the drawing says; what it does not say is left out.
function facts(d) {
  const yesNo = v => v === null ? null : t(v ? 'yes' : 'no')
  return [
    ['lap_fact_id', d.lap_id],
    ['lap_fact_diameter', d.diameter === null ? null : `${d.diameter} mm`],
    ['lap_fact_rim', yesNo(d.rim)],
    ['lap_fact_bottom', yesNo(d.bottom)],
    ['lap_fact_lid', yesNo(d.lid)],
    ['lap_fact_eve', d.eve],
    ['lap_fact_drawn', d.date_created],
    ['lap_fact_changed', d.date_modified],
    ['lap_fact_source', d.source],
    ['lap_fact_version', d.sw_version],
  ].filter(([, v]) => v !== null && v !== '').map(([key, value]) => ({ label: t(key), value }))
}

// The server draws the file anew, which takes a moment when it has a photo.
const downloading = ref(null)

async function download(d) {
  downloading.value = d.id
  try {
    await api.download(path(d, '&download=1'), `${d.caption}.svg`, { binary: true })
  } catch (e) {
    toast.add({ severity: 'error', summary: t(e.message), life: 5000 })
  } finally {
    downloading.value = null
  }
}

watch(() => [props.tb, props.recordId], load, { immediate: true })
watch([withPhoto, scale], draw)
onBeforeUnmount(() => { run++; forget() })
</script>

<style scoped>
.lap-older   { margin-top: 1rem; }
.lap-older ul { margin: .5rem 0 0; padding-left: 1.25rem; }
.lap-bar     { display: flex; gap: .5rem; align-items: center; flex-wrap: wrap; margin-bottom: .75rem; }
.lap-scale   { width: 6rem; }
.lap-list    { display: flex; flex-direction: column; gap: 1.5rem; }
.lap-drawing { margin: 0; display: flex; flex-wrap: wrap; gap: 1rem; align-items: flex-start; }
.lap-drawing :deep(.ant-image), .lap-drawing .ant-spin, .lap-drawing .ant-alert { flex: 3 1 18rem; min-width: 0; }
/* Drawings are black on white, also in dark mode. */
.lap-drawing :deep(.ant-image-img) { width: 100%; max-height: 22rem; object-fit: contain; background: #fff; border-radius: 4px; }
.lap-drawing figcaption { flex: 1 1 14rem; display: flex; flex-direction: column; gap: .5rem; align-items: flex-start; }
.lap-drawing dl { display: grid; grid-template-columns: auto 1fr; gap: .15rem .75rem; margin: 0; }
.lap-drawing dt { opacity: .7; }
.lap-drawing dd { margin: 0; overflow-wrap: anywhere; }
</style>

<style>
/* The preview is outside this component. A drawing has the size of the paper it is for: here it fills
   the screen instead. */
.lap-image .ant-image-preview-img { width: 92vw; height: 80vh; object-fit: contain; background: #fff; }
</style>
