<!--
  Runs one database action: a field per parameter and, for a group action, how many records the
  current search selects. The server refuses to run if that number has changed meanwhile.
-->
<template>
  <AModal
    :open="true"
    :title="action.label"
    :ok-text="t('db_actions_run')"
    :cancel-text="t('cancel')"
    :confirm-loading="running"
    :ok-button-props="{ disabled: !ready }"
    :mask-closable="false"
    @ok="run"
    @cancel="$emit('close')"
  >
    <p v-if="action.description" class="dba-hint">{{ action.description }}</p>

    <template v-if="isGroup">
      <ASpin v-if="count === null && !problem" />
      <AAlert v-else-if="count === 0" type="info" show-icon :message="t('no_record_found')" />
      <AAlert v-else-if="count > maxRecords" type="error" show-icon :message="t('db_actions_over_limit', { n: count, max: maxRecords })" />
      <AAlert v-else-if="count !== null" type="warning" show-icon :message="t('db_actions_will_run', { n: count })" data-test="db-action-count" />
    </template>

    <AForm layout="vertical" class="dba-form">
      <AFormItem v-for="p in action.params" :key="p.name" :label="p.label" :required="p.required">
        <ASwitch v-if="p.type === 'boolean'" v-model:checked="values[p.name]" />
        <AInputNumber v-else-if="p.type === 'number'" v-model:value="values[p.name]" class="dba-wide" />
        <AInput v-else-if="p.type === 'date'" type="date" :value="values[p.name] ?? ''" @update:value="v => values[p.name] = v" />
        <ASelect
          v-else-if="isChoice(p)"
          v-model:value="values[p.name]"
          :options="choices(p)"
          :placeholder="t('db_actions_choose')"
          option-filter-prop="label"
          show-search
          allow-clear
          class="dba-wide"
        />
        <AInput v-else :value="values[p.name] ?? ''" @update:value="v => values[p.name] = v" />
      </AFormItem>
    </AForm>

    <AAlert v-if="problem" type="error" show-icon :message="problem" />
  </AModal>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import {
  Alert as AAlert, Form as AForm, Input as AInput, InputNumber as AInputNumber,
  Modal as AModal, Select as ASelect, Spin as ASpin, Switch as ASwitch,
} from 'ant-design-vue'
import { useI18n } from '@/i18n'
import { useToast } from '@/composables/useNotify'
import { api } from '@/api'
import { initialValues, missingParams, paramPayload } from '@/utils/dbActions'

const AFormItem = AForm.Item

const props = defineProps({
  action:   { type: Object, required: true },
  recordId: { type: [Number, String], default: null },
  search:   { type: Object, default: null },
})
const emit = defineEmits(['close', 'done'])

const { t }  = useI18n()
const toast  = useToast()

const isGroup    = computed(() => props.action.scope === 'group')
const values     = reactive(initialValues(props.action.params))
const count      = ref(null)
const maxRecords = ref(0)
const running    = ref(false)
const problem    = ref(null)
const users      = ref([])
const vocabulary = ref({})   // name => [{ value, label }]

const ready = computed(() =>
  !missingParams(props.action.params, values).length &&
  (!isGroup.value || (count.value > 0 && count.value <= maxRecords.value))
)

const isChoice = p => ['select', 'user', 'vocabulary'].includes(p.type)

function choices(p) {
  if (p.type === 'select') return p.options
  if (p.type === 'user') return users.value
  return vocabulary.value[p.vocabulary] ?? []
}

// The function's own message (RAISE / SIGNAL) is the most useful thing there is.
function explain(res) {
  if (res.code === 'db_action_function_error' && res.detail) return res.detail
  return api.responseMessage(res, t, res.detail)
}

async function preview() {
  const res = await api.post(`/api/db-action/${props.action.id}/preview`, { search: props.search })
  if (res.status !== 'success') {
    problem.value = explain(res)
    return
  }
  count.value      = res.count
  maxRecords.value = res.max_records
}

async function loadChoices() {
  if (props.action.params.some(p => p.type === 'user')) {
    const res = await api.get('/api/users')
    users.value = (res.users ?? []).map(u => ({ value: Number(u.id), label: `${u.name} (${u.email})` }))
  }
  if (props.action.params.some(p => p.type === 'vocabulary')) {
    const res = await api.get('/api/vocabularies')
    vocabulary.value = Object.fromEntries(
      (res.vocs ?? []).map(v => [v.name, v.items.map(i => ({ value: i.def, label: i.label || i.def }))])
    )
  }
}

async function run() {
  running.value = true
  problem.value = null
  const body = { params: paramPayload(props.action.params, values) }
  if (isGroup.value) Object.assign(body, { search: props.search, expected_count: count.value })
  else body.id = Number(props.recordId)

  try {
    const res = await api.post(`/api/db-action/${props.action.id}/run`, body)
    if (res.status !== 'success') {
      problem.value = explain(res)
      // Show the new number, to be confirmed again.
      if (res.code === 'count_changed') await preview()
      return
    }
    toast.add({
      severity: 'success',
      summary:  res.message || t('ok_db_action_run'),
      detail:   t('db_actions_changed', { n: res.changed }),
      life:     6000,
    })
    emit('done')
    emit('close')
  } catch (e) {
    problem.value = e.message
  } finally {
    running.value = false
  }
}

onMounted(async () => {
  try {
    await Promise.all([loadChoices(), isGroup.value ? preview() : null])
  } catch (e) {
    problem.value = e.message
  }
})
</script>

<style scoped>
.dba-hint { color: var(--p-text-muted-color); }
.dba-form { margin-top: 0.75rem; }
.dba-wide { width: 100%; }
</style>
