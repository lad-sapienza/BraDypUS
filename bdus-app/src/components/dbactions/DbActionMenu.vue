<!-- The "Actions" button of a record or of a result list: nothing when there is no action. -->
<template>
  <template v-if="actions.length">
    <ADropdown :trigger="['click']" placement="bottomRight">
      <AButton size="small" data-test="db-actions">
        <template #icon><ThunderboltOutlined /></template>
        {{ t('db_actions_menu') }}
      </AButton>
      <template #overlay>
        <AMenu @click="({ key }) => chosen = actions.find(a => a.id === key)">
          <AMenuItem v-for="a in actions" :key="a.id" :title="a.description ?? undefined">{{ a.label }}</AMenuItem>
        </AMenu>
      </template>
    </ADropdown>
    <DbActionDialog
      v-if="chosen"
      :action="chosen"
      :record-id="recordId"
      :search="search"
      @close="chosen = null"
      @done="$emit('done')"
    />
  </template>
</template>

<script setup>
import { ref } from 'vue'
import { ThunderboltOutlined } from '@ant-design/icons-vue'
import { Button as AButton, Dropdown as ADropdown, Menu as AMenu } from 'ant-design-vue'
import { useI18n } from '@/i18n'
import DbActionDialog from './DbActionDialog.vue'

const AMenuItem = AMenu.Item

defineProps({
  actions:  { type: Array, required: true },
  recordId: { type: [Number, String], default: null },
  search:   { type: Object, default: null },
})
defineEmits(['done'])

const { t }  = useI18n()
const chosen = ref(null)
</script>
