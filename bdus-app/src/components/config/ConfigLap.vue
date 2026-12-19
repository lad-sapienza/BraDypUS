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
      <label>{{ t('lap_suffix') }}</label>
      <AInput v-model:value="suffix" :maxlength="20" placeholder="-D{n}" class="lap-input" />
      <small class="cfg-hint">{{ t('lap_suffix_hint') }}</small>
      <AAlert v-if="resembling" type="warning" show-icon :message="t('lap_suffix_resembles', resembling)" />
    </div>

    <div class="lap-row">
      <label><ASwitch v-model:checked="replaceById" size="small" /> {{ t('lap_replace_by_id') }}</label>
      <small class="cfg-hint">{{ t('lap_replace_by_id_hint') }}</small>
    </div>

    <div class="lap-actions">
      <AButton :loading="busy" :disabled="!matchField" @click="activate">
        {{ t(settings ? 'lap_save_settings' : 'lap_activate') }}
      </AButton>
      <AButton v-if="settings" @click="router.push(`/${route.params.app}/lap-style/${tb}`)">{{ t('lap_style_title') }}</AButton>
      <AButton v-if="settings" danger :loading="busy" @click="deactivate">{{ t('lap_deactivate') }}</AButton>
    </div>
  </div>
</template>

<script setup>
import { ref, watch } from 'vue'
import { Alert as AAlert, Button as AButton, Input as AInput, Select as ASelect, Switch as ASwitch } from 'ant-design-vue'
import { useRoute, useRouter } from 'vue-router'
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
const route  = useRoute()
const router = useRouter()
const toast = useToast()
const { loadTables } = useTables()

const matchField  = ref(null)
const suffix      = ref('-D{n}')
const replaceById = ref(false)
const resembling  = ref(0)
const busy        = ref(false)

watch(() => props.tb, () => { resembling.value = 0 })

watch(() => props.settings, (s) => {
  matchField.value  = s?.match_field ?? null
  suffix.value      = s?.suffix ?? '-D{n}'
  replaceById.value = !!s?.replace_by_id
}, { immediate: true })

async function send(request) {
  busy.value = true
  try {
    const res = await request()
    toast.add({ severity: res.status === 'success' ? 'success' : 'error', summary: t(res.code), life: 4000 })
    if (res.status === 'success') {
      resembling.value = res.resembling ?? 0
      if (res.redraws) toast.add({ severity: 'info', summary: t('lap_redraws_changed', res.redraws.superseded, res.redraws.restored), life: 6000 })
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
  match_field:  matchField.value,
  suffix:       suffix.value,
  replace_by_id: replaceById.value,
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
