<template>
  <div class="cfg-panel">
    <div class="cfg-panel-header">
      <h2><PictureOutlined /> {{ t('images') }}</h2>
      <div class="cfg-header-actions">
        <span v-if="dirty" class="cfg-dirty">{{ t('unsaved_changes') }}</span>
        <APopconfirm
          :title="t('cfg_discard_confirm')"
          :ok-text="t('yes')"
          :cancel-text="t('no')"
          :disabled="!dirty"
          @confirm="cancelChanges"
        >
          <AButton size="small" :disabled="!dirty || saving || loading">{{ t('cancel') }}</AButton>
        </APopconfirm>
        <AButton type="primary" size="small" :loading="saving" :disabled="!dirty || loading" @click="save">
          <template #icon><SaveOutlined /></template>
          {{ t('save') }}
        </AButton>
      </div>
    </div>

    <div v-if="loading" class="cfg-loading-center">
      <LoadingOutlined spin />
    </div>

    <AAlert v-if="error" type="error" :message="error" :closable="false" show-icon />

    <div v-if="!loading && form" class="cfg-form-body">

      <!-- ── Images ──────────────────────────────────────────────── -->
      <section class="cfg-section">
        <div class="cfg-section-title">{{ t('images') }}</div>

        <div class="cfg-form-row">
          <div class="cfg-form-field">
            <label>{{ t('max_image_size') }}</label>
            <AInput v-model:value="form.maxImageSize" size="small" placeholder="1500" />
          </div>
        </div>

        <div class="cfg-form-row">
          <div class="cfg-form-field">
            <label>{{ t('image_convert') }}</label>
            <ASwitch class="cfg-switch" v-model:checked="form.imageConvert" />
            <small class="cfg-hint">{{ t('image_convert_hint') }}</small>
          </div>
        </div>

        <div v-if="form.imageConvert" class="cfg-form-row">
          <div class="cfg-form-field">
            <label>{{ t('image_format') }}</label>
            <ASelect v-model:value="form.imageFormat" :options="imageFormatOptions" size="small" />
          </div>
          <div class="cfg-form-field">
            <label>{{ t('image_quality') }}</label>
            <AInputNumber v-model:value="form.imageQuality" :min="1" :max="100" size="small" />
          </div>
          <div class="cfg-form-field">
            <label>{{ t('image_dpi') }}</label>
            <AInputNumber v-model:value="form.imageDpi" :min="1" size="small" />
          </div>
        </div>
        <small v-if="form.imageConvert" class="cfg-hint">{{ t('image_convert_exif_hint') }}</small>

        <!-- Derived-image presets -->
        <div class="cfg-form-field" style="margin-top:1rem">
          <label>{{ t('image_presets') }}</label>
          <small class="cfg-hint">{{ t('image_presets_hint') }}</small>
          <div v-for="(p, i) in form.imagePresets" :key="i" class="cfg-preset">
          <div class="cfg-form-row" style="align-items:flex-end">
            <div class="cfg-form-field">
              <label>{{ t('preset_name') }}</label>
              <AInput v-model:value="p.name" size="small" placeholder="thumb-large" :maxlength="32" :disabled="isSystemPreset(p)" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('preset_width') }}</label>
              <AInputNumber v-model:value="p.width" :min="16" :max="10000" size="small" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('preset_height') }}</label>
              <AInputNumber v-model:value="p.height" :min="16" :max="10000" size="small" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('preset_fit') }}</label>
              <ASelect v-model:value="p.fit" :options="presetFitOptions" size="small" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('image_format') }}</label>
              <ASelect v-model:value="p.format" :options="imageFormatOptions" size="small" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('image_quality') }}</label>
              <AInputNumber v-model:value="p.quality" :min="1" :max="100" size="small" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('preset_watermark') }}</label>
              <ASwitch class="cfg-switch" :checked="!!p.watermark" @change="on => toggleWatermark(p, on)" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('preset_access') }}</label>
              <ASelect v-model:value="p.access" :options="presetAccessOptions" size="small" style="min-width:11rem" data-test="preset-access" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('preset_enabled') }}</label>
              <ASwitch class="cfg-switch" :checked="p.enabled !== false" :disabled="isSystemPreset(p)" data-test="preset-enabled"
                @change="on => p.enabled = on" />
            </div>
            <APopconfirm
              v-if="isSavedPreset(p)"
              :title="t('preset_clear_cache_confirm', p.name)"
              :ok-text="t('yes')"
              :cancel-text="t('no')"
              @confirm="clearCache(p.name)"
            >
              <AButton size="small" :loading="clearing === p.name">{{ t('preset_clear_cache') }}</AButton>
            </APopconfirm>
            <APopconfirm
              v-if="!isSystemPreset(p)"
              :title="p.name ? t('preset_delete_confirm', p.name) : t('preset_delete_confirm_unnamed')"
              :ok-text="t('delete')"
              :cancel-text="t('cancel')"
              ok-type="danger"
              @confirm="form.imagePresets.splice(i, 1)"
            >
              <AButton size="small" danger>{{ t('delete') }}</AButton>
            </APopconfirm>
          </div>
          <!-- What this preset does: published to anyone, switched off, or the built-in one -->
          <div class="cfg-preset-notes">
            <ATag v-if="p.access === 'public' && p.enabled !== false" color="orange" data-test="preset-public-tag">{{ t('preset_public_warning') }}</ATag>
            <ATag v-if="p.enabled === false" data-test="preset-disabled-tag">{{ t('preset_disabled_tag') }}</ATag>
            <ATag v-if="isSystemPreset(p)" color="blue">{{ t('preset_builtin_tag') }}</ATag>
          </div>
          <div v-if="p.watermark" class="cfg-form-row" style="align-items:flex-end; margin-left:1rem">
            <div class="cfg-form-field" style="flex:2; min-width:14rem">
              <label>{{ t('wm_text') }}</label>
              <AInput v-model:value="p.watermark.text" size="small" :maxlength="200" placeholder="© {{attribution}}" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('wm_position') }}</label>
              <ASelect v-model:value="p.watermark.position" :options="watermarkPositionOptions" size="small" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('wm_color') }}</label>
              <input type="color" v-model="p.watermark.color" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('wm_background') }}</label>
              <span>
                <ASwitch class="cfg-switch" :checked="!!p.watermark.background"
                  @change="on => p.watermark.background = on ? '#000000' : null" />
                <input v-if="p.watermark.background" type="color" v-model="p.watermark.background" style="margin-left:.5rem" />
              </span>
            </div>
            <div class="cfg-form-field">
              <label>{{ t('wm_opacity') }}</label>
              <AInputNumber v-model:value="p.watermark.opacity" :min="0" :max="100" size="small" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('wm_size') }}</label>
              <AInputNumber v-model:value="p.watermark.size" :min="1" :max="20" size="small" />
            </div>
            <div class="cfg-form-field">
              <label>{{ t('wm_margin') }}</label>
              <AInputNumber v-model:value="p.watermark.margin" :min="0" :max="25" size="small" />
            </div>
          </div>
          <small v-if="p.watermark" class="cfg-hint" style="margin-left:1rem">{{ t('wm_hint') }}</small>
          </div>
          <div>
            <AButton size="small" :disabled="form.imagePresets.length >= 20" @click="addPreset">{{ t('add_preset') }}</AButton>
          </div>
          <small class="cfg-hint">{{ t('preset_url_hint') }}</small>
        </div>

      </section>

    </div>
  </div>
</template>

<script setup>
import { LoadingOutlined, PictureOutlined, SaveOutlined } from '@ant-design/icons-vue'
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import { Button as AButton, Input, Select as ASelect, Alert as AAlert, Popconfirm as APopconfirm, Switch as ASwitch, InputNumber as AInputNumber, Tag as ATag } from 'ant-design-vue'
import { useToast, useConfirm } from '@/composables/useNotify'
import { useI18n } from '@/i18n'
import { api } from '@/api'

const AInput = Input

const { t }   = useI18n()
const toast   = useToast()
const confirm = useConfirm()
const router  = useRouter()

// Owns the image settings of the application (conversion, max size, derived-image presets).
// Saved on its own through PUT /api/config/app: the server writes only the keys it is given.
const IMAGE_KEYS = ['maxImageSize', 'imageConvert', 'imageFormat', 'imageQuality', 'imageDpi', 'imagePresets']

const loading  = ref(false)
const saving   = ref(false)
const error    = ref(null)
const form     = ref(null)
// JSON of the form as last loaded or saved: what "unsaved changes" is measured against.
const saved    = ref('')
const clearing = ref(null)   // name of the preset whose cache is being emptied

const presetFitOptions = computed(() => [
  { value: 'cover',  label: t('preset_fit_cover') },
  { value: 'inside', label: t('preset_fit_inside') },
])
const WM_POSITIONS = ['top-left', 'top', 'top-right', 'left', 'center', 'right', 'bottom-left', 'bottom', 'bottom-right']
const watermarkPositionOptions = computed(() => WM_POSITIONS.map(v => ({ value: v, label: t('wm_pos_' + v.replace('-', '_')) })))
function toggleWatermark(p, on) {
  if (on) {
    p.watermark = { text: '© {{attribution}}', position: 'bottom-right', color: '#ffffff', background: '#000000', opacity: 60, margin: 2, size: 4 }
  } else {
    delete p.watermark
  }
}
const imageFormatOptions = [
  { value: 'webp', label: 'WebP' },
  { value: 'jpg',  label: 'JPG' },
]


const dirty = computed(() => !!form.value && !loading.value && JSON.stringify(form.value) !== saved.value)

function snapshot() {
  saved.value = JSON.stringify(form.value)
}

// Discard the edits: back to what was loaded or last saved.
function cancelChanges() {
  if (saved.value) form.value = JSON.parse(saved.value)
}

// Only presets already saved have a cache; a new or renamed one has nothing yet.
function isSavedPreset(p) {
  if (!p.name || !saved.value) return false
  return (JSON.parse(saved.value).imagePresets ?? []).some(sp => sp.name === p.name)
}

async function clearCache(name) {
  clearing.value = name
  try {
    const res = await api.post(`/api/config/image-presets/${encodeURIComponent(name)}/purge`, {})
    const ok  = res.status === 'success'
    toast.add({
      severity: ok ? 'success' : 'error',
      summary:  ok ? t('ok_preset_cache_purged') : t(res.code),
      detail:   ok ? t('preset_cache_removed', res.removed ?? 0) : undefined,
      life: 4000
    })
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    clearing.value = null
  }
}

function addPreset() {
  // New presets follow the original: nothing is published unless you choose to
  form.value.imagePresets.push({ name: '', width: 800, height: 600, fit: 'cover', format: 'webp', quality: 80, access: 'inherit', enabled: true })
}

// The built-in `thumb` feeds the table and card views: it can be redefined but never removed or switched off.
const isSystemPreset = p => p?.name === 'thumb'
const presetAccessOptions = computed(() => [
  { value: 'inherit', label: t('preset_access_inherit') },
  { value: 'public',  label: t('preset_access_public') },
])

async function load() {
  loading.value = true
  error.value   = null
  try {
    const res = await api.get('/api/config/app')
    if (res.status === 'error') throw new Error(t(res.code))
    form.value = Object.fromEntries(IMAGE_KEYS.map(k => [k, res.main[k]]))
    form.value.imagePresets = Array.isArray(res.main.imagePresets)
      ? res.main.imagePresets.map(p => ({ ...p, ...(p.watermark ? { watermark: { ...p.watermark } } : {}) }))
      : []
    snapshot()
  } catch (e) {
    error.value = e.message
  } finally {
    loading.value = false
  }
}

async function save() {
  saving.value = true
  try {
    const res = await api.put('/api/config/app', JSON.parse(JSON.stringify(form.value)))
    if (res.status === 'success') snapshot()
    toast.add({
      severity: res.status === 'success' ? 'success' : 'error',
      summary:  t('saved'),
      detail:   api.responseMessage(res, t),
      life: 4000
    })
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    saving.value = false
  }
}

// ── Unsaved changes guard (same as the app settings panel) ────────
const removeGuard = router.beforeEach((to, from) => {
  if (!dirty.value || to.path === from.path) return true
  return new Promise(resolve => {
    confirm.require({
      message:  t('unsaved_changes_warning'),
      header:   t('unsaved_changes'),
      icon:     'pi pi-exclamation-triangle',
      severity: 'warn',
      accept:   () => resolve(true),
      reject:   () => resolve(false),
    })
  })
})

function warnBeforeUnload(e) {
  if (!dirty.value) return
  e.preventDefault()
  e.returnValue = ''
}
window.addEventListener('beforeunload', warnBeforeUnload)

onUnmounted(() => {
  removeGuard()
  window.removeEventListener('beforeunload', warnBeforeUnload)
})

onMounted(load)
</script>

<style scoped>
.cfg-panel {
  flex: 1;
  display: flex;
  flex-direction: column;
  overflow: hidden;
}
.cfg-panel-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 1rem 1.25rem 0.75rem;
  border-bottom: 1px solid var(--p-content-border-color);
  flex-shrink: 0;
}
.cfg-panel-header h2 {
  margin: 0;
  font-size: 1rem;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 0.5rem;
}
.cfg-header-actions {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}
.cfg-dirty {
  font-size: 0.78rem;
  color: var(--p-text-muted-color);
}
.cfg-loading-center {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 2rem;
  color: var(--p-text-muted-color);
}
.cfg-form-body {
  flex: 1;
  overflow-y: auto;
  padding: 1rem 1.25rem;
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
}
.cfg-section {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
}
.cfg-section-title {
  font-weight: 700;
  font-size: 0.78rem;
  text-transform: uppercase;
  letter-spacing: 0.07em;
  color: var(--p-text-muted-color);
  border-bottom: 1px solid var(--p-content-border-color);
  padding-bottom: 0.35rem;
}
.cfg-form-row {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
  gap: 0.75rem;
}
.cfg-form-field {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
}
.cfg-form-field label {
  font-size: 0.8rem;
  font-weight: 500;
  color: var(--p-text-muted-color);
  display: flex;
  align-items: center;
  gap: 0.4rem;
}
.cfg-hint {
  font-size: 0.72rem;
  color: var(--p-text-muted-color);
  line-height: 1.3;
}
.cfg-switch {
  /* .cfg-form-field is a column flex container — without this the switch
     stretches to the field's full cross-axis width instead of keeping its
     own ~44px track (AntD sets width:auto, so it inherits stretch). */
  align-self: flex-start;
}
.cfg-readonly-badge {
  font-size: 0.65rem;
  background: var(--p-content-hover-background);
  color: var(--p-text-muted-color);
  padding: 0.05rem 0.3rem;
  border-radius: 3px;
}
</style>
