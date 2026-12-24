<script setup>
import { ref, watch } from 'vue';
import { Button, Checkbox, Dialog } from 'primevue';
import { t } from '../utils/i18n.js';

const props = defineProps({ client: { type: Object, default: null } });
const emit = defineEmits(['close', 'confirm']);

const revoke = ref(true);

watch(
  () => props.client,
  () => {
    revoke.value = true;
  }
);
</script>

<template>
  <Dialog
    :visible="!!client"
    modal
    :header="t('mxapi_client_regenerate')"
    :style="{ width: '32rem' }"
    :breakpoints="{ '48rem': '95vw' }"
    class="vueApp mxapi-app"
    @update:visible="emit('close')"
  >
    <p>{{ t('mxapi_client_regenerate_confirm') }}</p>
    <div class="mxapi-revoke">
      <Checkbox v-model="revoke" binary input-id="mxapi-regenerate-revoke" />
      <label for="mxapi-regenerate-revoke">{{ t('mxapi_client_regenerate_revoke') }}</label>
    </div>

    <template #footer>
      <Button :label="t('mxapi_cancel')" severity="secondary" text @click="emit('close')" />
      <Button :label="t('mxapi_client_regenerate_short')" @click="emit('confirm', revoke)" />
    </template>
  </Dialog>
</template>

<style scoped>
.mxapi-revoke {
  display: flex;
  gap: 0.5rem;
  align-items: center;
}
</style>
