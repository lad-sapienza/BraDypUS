<template>
  <div class="cfg-lap">
    <div class="cfg-section-title">{{ t('lap_plugin') }}</div>
    <p class="cfg-hint">{{ t('lap_plugin_hint') }}</p>

    <div class="lap-row">
      <label>{{ t('lap_match_field') }}</label>
      <ASelect v-model:value="matchField" :options="fieldOptions" :placeholder="t('lap_match_field')" class="lap-input" />
      <small class="cfg-hint">{{ t('lap_match_field_hint') }}</small>
    </div>
    <div class="lap-row">
      <label>{{ t('lap_photo_keyword') }}</label>
      <AInput v-model:value="keyword" class="lap-input" :maxlength="100" />
      <small class="cfg-hint">{{ t('lap_photo_keyword_hint') }}</small>
    </div>
    <div class="lap-row">
      <label>{{ t('lap_strip_suffix') }}</label>
      <div><ASwitch v-model:checked="stripSuffix" /></div>
    </div>

    <div class="lap-actions">
      <AButton :loading="busy" :disabled="!matchField || !keyword.trim()" @click="activate">
        {{ t(settings ? 'lap_save_settings' : 'lap_activate') }}
      </AButton>
      <AButton v-if="settings" danger :loading="busy" @click="deactivate">{{ t('lap_deactivate') }}</AButton>
    </div>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { Button as AButton, Input as AInput, Select as ASelect, Switch as ASwitch } from 'ant-design-vue'
import { api } from '@/api'
import { useI18n } from '@/i18n'
import { useToast } from '@/composables/useNotify'
import { useTables } from '@/composables/useTables'

const props = defineProps({
  tb:           { type: String, required: true },
  settings:     { type: Object, default: null },
  fieldOptions: { type: Array,  default: () => [] },
})
const emit = defineEmits(['changed'])

const { t } = useI18n()
const toast = useToast()
const { loadTables } = useTables()

const matchField  = ref(null)
const keyword     = ref('lap')
const stripSuffix = ref(true)
const busy        = ref(false)

watch(() => props.settings, (s) => {
  matchField.value  = s?.match_field ?? null
  keyword.value     = s?.photo_keyword ?? 'lap'
  stripSuffix.value = s?.strip_suffix ?? true
}, { immediate: true })

async function send(request) {
  busy.value = true
  try {
    const res = await request()
    toast.add({ severity: res.status === 'success' ? 'success' : 'error', summary: t(res.code), life: 4000 })
    if (res.status === 'success') {
      await loadTables(true)
      emit('changed')
    }
  } catch (e) {
    toast.add({ severity: 'error', summary: e.message, life: 4000 })
  } finally {
    busy.value = false
  }
}

const activate = () => send(() => api.post(`/api/config/table/${props.tb}/lap`, {
  match_field:   matchField.value,
  photo_keyword: keyword.value.trim(),
  strip_suffix:  stripSuffix.value,
}))

const deactivate = () => send(() => api.delete(`/api/config/table/${props.tb}/lap`, {}))
</script>

<style scoped>
/* Same look as the other sections of ConfigTableForm, whose styles are scoped. */
.cfg-section-title {
  font-weight: 700;
  font-size: 0.78rem;
  text-transform: uppercase;
  letter-spacing: 0.07em;
  color: var(--p-text-muted-color);
  border-bottom: 1px solid var(--p-content-border-color);
  padding-bottom: 0.35rem;
}
.cfg-hint { font-size: 0.72rem; color: var(--p-text-muted-color); line-height: 1.3; }
.lap-row     { display: flex; flex-direction: column; gap: .25rem; margin-bottom: .75rem; max-width: 28rem; }
.lap-input   { width: 100%; }
.lap-actions { display: flex; gap: .5rem; }
</style>
