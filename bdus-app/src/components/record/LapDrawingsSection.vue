<template>
  <fieldset v-if="drawings.length" class="record-section">
    <legend class="record-section-title">{{ t('lap_drawings') }}</legend>

    <div class="lap-bar">
      <label>{{ t('lap_drawing_scale') }}</label>
      <ASelect v-model:value="scale" :options="scales" class="lap-scale" />
      <template v-if="hasPhotos">
        <ASwitch v-model:checked="withPhoto" size="small" />
        <span>{{ t('lap_drawing_with_photo') }}</span>
      </template>
    </div>

    <div class="lap-list">
      <figure v-for="d in drawings" :key="d.id" class="lap-drawing">
        <img v-if="images[d.id]" :src="images[d.id]" :alt="d.caption" />
        <ASpin v-else-if="!errors[d.id]" />
        <AAlert v-else type="warning" :message="t(errors[d.id])" show-icon />
        <figcaption>
          <strong>{{ d.caption }}</strong>
          <span class="lap-meta">{{ d.source }} · {{ d.modified }}</span>
          <AButton size="small" :disabled="!images[d.id]" @click="download(d)">{{ t('lap_drawing_download') }}</AButton>
        </figcaption>
      </figure>
    </div>
  </fieldset>
</template>

<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { Alert as AAlert, Button as AButton, Select as ASelect, Spin as ASpin, Switch as ASwitch } from 'ant-design-vue'
import { api } from '@/api'
import { useI18n } from '@/i18n'

const props = defineProps({
  tb:       { type: String, required: true },
  recordId: { type: [String, Number], required: true },
})
const { t } = useI18n()

const drawings  = ref([])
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
  const res = await api.get(`/api/lap/${props.tb}/record/${props.recordId}`)
  if (res.status !== 'success') return
  drawings.value = res.drawings
  await draw()
}

const download = (d) => api.download(path(d, '&download=1'), `${d.caption}.svg`)

watch(() => [props.tb, props.recordId], load, { immediate: true })
watch([withPhoto, scale], draw)
onBeforeUnmount(() => { run++; forget() })
</script>

<style scoped>
.lap-bar     { display: flex; gap: .5rem; align-items: center; flex-wrap: wrap; margin-bottom: .75rem; }
.lap-scale   { width: 6rem; }
.lap-list    { display: grid; grid-template-columns: repeat(auto-fill, minmax(18rem, 1fr)); gap: 1rem; }
.lap-drawing { margin: 0; display: flex; flex-direction: column; gap: .5rem; }
/* Drawings are black on white, also in dark mode. */
.lap-drawing img { width: 100%; max-height: 22rem; object-fit: contain; background: #fff; border-radius: 4px; }
.lap-drawing figcaption { display: flex; gap: .5rem; align-items: center; flex-wrap: wrap; }
.lap-meta    { opacity: .7; flex: 1; }
</style>
