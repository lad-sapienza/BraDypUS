<template>
  <AppLayout>
    <div class="lap-style">
      <div class="ls-head">
        <router-link :to="`/${route.params.app}/config/tables/${tb}`">← {{ t('lap_style_back') }}</router-link>
        <h2>{{ t('lap_style_title') }} <small>{{ tableLabel }}</small></h2>
        <div class="ls-actions">
          <AButton :disabled="!style" @click="reset">{{ t('lap_style_reset') }}</AButton>
          <AButton type="primary" :disabled="!dirty" :loading="saving" @click="save">{{ t('save') }}</AButton>
        </div>
      </div>

      <AAlert v-if="error" type="error" :message="error" show-icon />
      <ASpin v-else-if="!style" />

      <div v-else class="ls-body">
        <div class="ls-form">
          <section>
            <h3>{{ t('lap_style_lines') }}</h3>
            <table class="ls-lines">
              <thead>
                <tr>
                  <th>{{ t('lap_style_element') }}</th>
                  <th>{{ t('lap_style_visible') }}</th>
                  <th>{{ t('lap_style_width') }}</th>
                  <th>{{ t('lap_style_colour') }}</th>
                  <th>{{ t('lap_style_dash') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="el in ELEMENTS" :key="el">
                  <td>{{ t('lap_style_el_' + el) }}</td>
                  <td><ACheckbox v-model:checked="style[el].visible" /></td>
                  <td><AInputNumber v-model:value="style[el].width" :min="0.01" :max="5" :step="0.05" size="small" class="ls-num" /></td>
                  <td>
                    <template v-if="el === 'detail'">
                      <ACheckbox :checked="style[el].colour !== null" @change="e => style[el].colour = e.target.checked ? '#000000' : null">
                        <span v-if="style[el].colour === null">{{ t('lap_style_as_drawing') }}</span>
                      </ACheckbox>
                      <input v-if="style[el].colour !== null" v-model="style[el].colour" type="color" />
                    </template>
                    <input v-else v-model="style[el].colour" type="color" />
                  </td>
                  <td><ASelect v-model:value="style[el].dash" :options="dashOptions" size="small" class="ls-dash" /></td>
                </tr>
              </tbody>
            </table>

            <div class="ls-grid">
              <label>{{ t('lap_style_section_fill') }}</label>
              <div>
                <ACheckbox :checked="style.section.fill !== 'none'" @change="e => style.section.fill = e.target.checked ? '#000000' : 'none'" />
                <input v-if="style.section.fill !== 'none'" v-model="style.section.fill" type="color" />
              </div>
              <label>{{ t('lap_style_detail_fill') }}</label>
              <div>
                <ACheckbox :checked="style.detail.fill !== null" @change="e => style.detail.fill = e.target.checked ? '#000000' : null">
                  <span v-if="style.detail.fill === null">{{ t('lap_style_as_drawing') }}</span>
                </ACheckbox>
                <input v-if="style.detail.fill !== null" v-model="style.detail.fill" type="color" />
              </div>
              <template v-for="kind in ['dashed', 'dotted']" :key="kind">
                <label>{{ t('lap_style_pattern_' + kind) }}</label>
                <div class="ls-pair">
                  <AInputNumber v-model:value="style.patterns[kind][0]" :min="0.1" :max="20" :step="0.1" size="small" class="ls-num" />
                  <AInputNumber v-model:value="style.patterns[kind][1]" :min="0.1" :max="20" :step="0.1" size="small" class="ls-num" />
                </div>
              </template>
              <label>{{ t('lap_style_rim_gap') }}</label>
              <AInputNumber v-model:value="style.rim.gap" :min="0" :max="50" :step="0.5" :placeholder="t('lap_style_as_drawing')" size="small" class="ls-wide" />
              <label>{{ t('lap_style_break_gap') }}</label>
              <AInputNumber v-model:value="style.axis.break_gap" :min="0" :max="50" :step="0.5" :placeholder="t('lap_style_as_drawing')" size="small" class="ls-wide" />
              <label>{{ t('lap_style_break_length') }}</label>
              <AInputNumber v-model:value="style.axis.break_length" :min="0" :max="50" :step="0.5" :placeholder="t('lap_style_as_drawing')" size="small" class="ls-wide" />
            </div>
          </section>

          <section>
            <h3>{{ t('lap_style_layout') }}</h3>
            <div class="ls-grid">
              <label>{{ t('lap_style_side') }}</label>
              <ASelect :value="style.layout.side ?? AUTO" :options="choices('left', 'right')" size="small" class="ls-wide" @change="v => style.layout.side = orNull(v)" />
              <label>{{ t('lap_style_photo') }}</label>
              <ASelect :value="style.layout.photo ?? AUTO" :options="choices('front', 'behind')" size="small" class="ls-wide" @change="v => style.layout.photo = orNull(v)" />
              <label>{{ t('lap_style_annotations') }}</label>
              <div><ASwitch v-model:checked="style.annotation.visible" size="small" /></div>
            </div>
          </section>

          <section>
            <h3>{{ t('lap_style_texts') }}</h3>
            <div class="ls-grid">
              <label>{{ t('lap_style_font') }}</label>
              <AInput v-model:value="style.text.family" size="small" />
              <label>{{ t('lap_style_font_size') }}</label>
              <AInputNumber v-model:value="style.text.size" :min="0.5" :max="20" :step="0.25" size="small" class="ls-num" />
              <label>{{ t('lap_style_colour') }}</label>
              <div><input v-model="style.text.colour" type="color" /></div>
              <label>{{ t('lap_style_diameter') }}</label>
              <ASelect :value="style.diameter.visible === null ? AUTO : String(style.diameter.visible)" :options="yesNo" size="small" class="ls-wide"
                @change="v => style.diameter.visible = v === AUTO ? null : v === 'true'" />
              <label>{{ t('lap_style_prefix') }}</label>
              <AInput v-model:value="style.diameter.prefix" size="small" :maxlength="20" />
              <label>{{ t('lap_style_suffix') }}</label>
              <AInput v-model:value="style.diameter.suffix" size="small" :maxlength="20" />
              <label>{{ t('lap_style_decimals') }}</label>
              <AInputNumber v-model:value="style.diameter.decimals" :min="0" :max="3" :precision="0" size="small" class="ls-num" />
              <label>{{ t('lap_style_comma') }}</label>
              <div><ASwitch v-model:checked="style.diameter.comma" size="small" /></div>
              <label>{{ t('lap_style_diameter_distance') }}</label>
              <AInputNumber v-model:value="style.diameter.distance" :min="0" :max="50" :step="0.5" size="small" class="ls-num" />
            </div>
          </section>

          <section>
            <h3>{{ t('lap_style_scalebar') }}</h3>
            <div class="ls-grid">
              <label>{{ t('lap_style_visible') }}</label>
              <div><ASwitch v-model:checked="style.scalebar.visible" size="small" /></div>
              <label>{{ t('lap_style_bar_length') }}</label>
              <AInputNumber v-model:value="style.scalebar.length" :min="1" :max="5000" :step="10" :placeholder="t('lap_style_automatic')" size="small" class="ls-wide" />
              <label>{{ t('lap_style_bar_height') }}</label>
              <AInputNumber v-model:value="style.scalebar.height" :min="0.2" :max="20" :step="0.2" size="small" class="ls-num" />
              <label>{{ t('lap_style_width') }}</label>
              <AInputNumber v-model:value="style.scalebar.width" :min="0.01" :max="5" :step="0.05" size="small" class="ls-num" />
              <label>{{ t('lap_style_colour') }}</label>
              <div><input v-model="style.scalebar.colour" type="color" /></div>
              <label>{{ t('lap_style_bar_distance') }}</label>
              <AInputNumber v-model:value="style.scalebar.distance" :min="0" :max="50" :step="0.5" size="small" class="ls-num" />
              <label>{{ t('lap_style_label_gap') }}</label>
              <AInputNumber v-model:value="style.scalebar.label_gap" :min="0" :max="50" :step="0.2" size="small" class="ls-num" />
            </div>
          </section>

          <section>
            <h3>{{ t('lap_style_caption') }}</h3>
            <div class="ls-grid">
              <label>{{ t('lap_style_visible') }}</label>
              <div><ASwitch v-model:checked="style.caption.visible" size="small" /></div>
              <label>{{ t('lap_style_caption_distance') }}</label>
              <AInputNumber v-model:value="style.caption.distance" :min="0" :max="50" :step="0.2" size="small" class="ls-num" />
            </div>
            <ATextarea v-model:value="style.caption.template" :auto-size="{ minRows: 2, maxRows: 6 }" :maxlength="500" placeholder="{{caption}}" />
            <p class="ls-hint">{{ t('lap_style_template_hint') }}</p>
            <ASelect :value="null" :options="placeholders" :placeholder="t('lap_style_insert')" show-search option-filter-prop="label"
              size="small" class="ls-wide" @change="insert" />
          </section>

          <section>
            <h3>{{ t('lap_style_metadata') }}</h3>
            <p class="ls-hint">{{ t('lap_style_metadata_hint') }}</p>
            <div class="ls-grid">
              <label>{{ t('lap_style_metadata_fields') }}</label>
              <ASelect v-model:value="style.metadata.fields" mode="multiple" :options="fieldOptions" option-filter-prop="label" size="small" />
              <label>{{ t('lap_style_creator') }}</label>
              <AInput v-model:value="style.metadata.creator" size="small" :maxlength="200" />
              <label>{{ t('lap_style_rights') }}</label>
              <AInput v-model:value="style.metadata.rights" size="small" :maxlength="200" placeholder="CC BY 4.0" />
            </div>
          </section>
        </div>

        <div class="ls-preview">
          <AAlert v-if="!drawings.length" type="info" :message="t('lap_style_no_drawing')" show-icon />
          <template v-else>
            <div class="ls-preview-bar">
              <ASelect v-model:value="drawing" :options="drawings.map(d => ({ value: d.id, label: d.label }))"
                show-search option-filter-prop="label" size="small" class="ls-drawing" />
              <ASegmented v-model:value="scale" :options="[{ value: 1, label: '1:1' }, { value: 2, label: '1:2' }, { value: 3, label: '1:3' }]" />
              <ASegmented v-model:value="zoom" :options="zoomOptions" />
              <span><ASwitch v-model:checked="photo" size="small" /> {{ t('lap_drawing_with_photo') }}</span>
            </div>
            <AAlert v-if="previewError" type="warning" :message="previewError" show-icon />
            <div class="ls-paper">
              <img v-if="image" :src="image" :class="{ fit: zoom === 0 }" :style="zoom ? { width: natural * zoom + 'px' } : null"
                alt="" @load="e => natural = e.target.naturalWidth" />
            </div>
          </template>
        </div>
      </div>
    </div>
  </AppLayout>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import {
  Alert as AAlert, Button as AButton, Checkbox as ACheckbox, Input as AInput, InputNumber as AInputNumber,
  Segmented as ASegmented, Select as ASelect, Spin as ASpin, Switch as ASwitch, Textarea as ATextarea,
} from 'ant-design-vue'
import AppLayout from '@/components/AppLayout.vue'
import { api } from '@/api'
import { useI18n } from '@/i18n'
import { useConfirm, useToast } from '@/composables/useNotify'
import { useTables } from '@/composables/useTables'

const ELEMENTS = ['section', 'contour', 'axis', 'rim', 'base', 'inflection', 'break', 'measure', 'detail']
const AUTO = 'auto'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const { tables, loadTables } = useTables()

const tb = computed(() => route.params.tb)
const tableLabel = computed(() => tables.value.find(x => x.name === tb.value)?.label ?? tb.value)

const style    = ref(null)
const defaults = ref(null)
const saved    = ref('')
const fields   = ref([])
const drawings = ref([])
const error    = ref(null)
const saving   = ref(false)

const dirty = computed(() => style.value !== null && JSON.stringify(style.value) !== saved.value)
const copy = (v) => JSON.parse(JSON.stringify(v))

const orNull = (v) => (v === AUTO ? null : v)
const choices = (...values) => [AUTO, ...values].map(v => ({ value: v, label: t(v === AUTO ? 'lap_style_as_drawing' : 'lap_style_' + v) }))
const yesNo = computed(() => [
  { value: AUTO, label: t('lap_style_as_drawing') }, { value: 'true', label: t('yes') }, { value: 'false', label: t('no') },
])
const dashOptions = computed(() => ['solid', 'dashed', 'dotted'].map(v => ({ value: v, label: t('lap_style_' + v) })))
const fieldOptions = computed(() => fields.value.map(f => ({ value: f.name, label: f.label })))
const placeholders = computed(() => [
  ...['caption', 'scale', 'lap.id', 'lap.diameter_cm', 'lap.diameter_mm', 'lap.eve', 'lap.date', 'lap.source']
    .map(v => ({ value: v, label: `{{${v}}}` })),
  ...fields.value.map(f => ({ value: f.name, label: `${f.label} — {{${f.name}}}` })),
])
const insert = (name) => { style.value.caption.template += `{{${name}}}` }

/** The defaults with the stored values over them. */
function merged(custom) {
  const out = copy(defaults.value)
  for (const [group, values] of Object.entries(custom ?? {})) Object.assign(out[group], copy(values))
  return out
}

async function load() {
  await loadTables()
  const res = await api.get(`/api/config/table/${tb.value}/lap/style`)
  if (res.status !== 'success') { error.value = t(res.code); return }
  defaults.value = res.defaults
  fields.value   = res.fields
  drawings.value = res.drawings
  style.value    = merged(res.style)
  saved.value    = JSON.stringify(style.value)
  drawing.value  = res.drawings[0]?.id ?? null
}

async function save() {
  saving.value = true
  try {
    const res = await api.post(`/api/config/table/${tb.value}/lap/style`, { style: copy(style.value) })
    if (res.status === 'success') saved.value = JSON.stringify(style.value)
    toast.add({ severity: res.status === 'success' ? 'success' : 'error', summary: t(res.code), detail: res.detail, life: 4000 })
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    saving.value = false
  }
}

/** Back to the defaults, in the form only: nothing changes until saved. */
function reset() {
  style.value = copy(defaults.value)
}

// ── Preview ──────────────────────────────────────────────────────────────────
const drawing      = ref(null)
const scale        = ref(3)
const zoom         = ref(0)   // 0: fitted to the box; n: n times the size on paper
const natural      = ref(0)
const photo        = ref(true)
const image        = ref(null)
const previewError = ref(null)
const zoomOptions  = computed(() => [
  { value: 0, label: t('lap_style_fit') }, { value: 1, label: t('lap_style_print_size') }, { value: 2, label: '×2' },
])

let timer = null
let run = 0

function show(url) {
  if (image.value) URL.revokeObjectURL(image.value)
  image.value = url
}

async function draw() {
  if (!drawing.value) return
  const mine = ++run
  try {
    const blob = await api.getBlob(`/api/config/table/${tb.value}/lap/style/preview`, {
      drawing: drawing.value, style: copy(style.value), scale: scale.value, photo: photo.value,
    })
    if (mine !== run) return
    previewError.value = null
    show(URL.createObjectURL(blob))
  } catch (e) {
    if (mine === run) previewError.value = t(e.message)
  }
}

watch([style, drawing, scale, photo], () => {
  clearTimeout(timer)
  timer = setTimeout(draw, 300)
}, { deep: true })

// ── Unsaved changes ─────────────────────────────────────────────────────────
const removeGuard = router.beforeEach((to, from) => {
  if (!dirty.value || to.path === from.path) return true
  return new Promise(resolve => {
    confirm.require({
      message: t('unsaved_changes_warning'),
      header:  t('unsaved_changes'),
      severity: 'warn',
      accept:  () => resolve(true),
      reject:  () => resolve(false),
    })
  })
})
const warnBeforeUnload = (e) => {
  if (!dirty.value) return
  e.preventDefault()
  e.returnValue = ''
}
window.addEventListener('beforeunload', warnBeforeUnload)

onMounted(load)
onBeforeUnmount(() => {
  run++
  clearTimeout(timer)
  removeGuard()
  window.removeEventListener('beforeunload', warnBeforeUnload)
  show(null)
})
</script>

<style scoped>
.lap-style     { padding: 1rem; display: flex; flex-direction: column; gap: 1rem; }
.ls-head       { display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; }
.ls-head h2    { margin: 0; flex: 1; }
.ls-head small { opacity: .6; font-weight: 400; }
.ls-actions    { display: flex; gap: .5rem; }
.ls-body       { display: flex; gap: 1.5rem; align-items: flex-start; flex-wrap: wrap; }
.ls-form       { flex: 1 1 28rem; max-width: 40rem; display: flex; flex-direction: column; gap: 1.5rem; min-width: 0; }
.ls-form section { display: flex; flex-direction: column; gap: .5rem; overflow-x: auto; }
.ls-form h3    { margin: 0; }
.ls-lines      { border-collapse: collapse; }
.ls-lines th, .ls-lines td { text-align: left; padding: .2rem .5rem .2rem 0; white-space: nowrap; }
.ls-grid       { display: grid; grid-template-columns: minmax(10rem, max-content) 1fr; gap: .4rem .75rem; align-items: center; }
.ls-num        { width: 6rem; }
.ls-wide       { width: 100%; max-width: 18rem; }
.ls-dash       { width: 9rem; }
.ls-pair       { display: flex; gap: .5rem; }
.ls-hint       { opacity: .7; margin: 0; }
.ls-preview    { flex: 1 1 24rem; position: sticky; top: 0; display: flex; flex-direction: column; gap: .5rem; min-width: 0; }
.ls-preview-bar { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
.ls-drawing    { width: 16rem; }
/* Drawings are black on white, also in dark mode. */
.ls-paper      { background: #fff; border-radius: 4px; padding: .5rem; overflow: auto; max-height: 75vh; }
.ls-paper img.fit { width: 100%; max-height: 70vh; object-fit: contain; display: block; }
.ls-paper img  { display: block; }
</style>
