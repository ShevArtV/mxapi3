<script setup>
import { onMounted, ref } from 'vue';
import { Button, Column, DataTable, Message, useConfirm } from 'primevue';
import { TokenApi, errorMessage, listOf } from '../api/connector.js';
import { t } from '../utils/i18n.js';

const props = defineProps({ userId: { type: Number, required: true } });
const emit = defineEmits(['revoked']);

const LIMIT = 20;

const tokens = ref([]);
const total = ref(0);
const first = ref(0);
const loading = ref(true);
const error = ref('');
const confirm = useConfirm();

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const res = await TokenApi.getList(props.userId, first.value, LIMIT);
    tokens.value = listOf(res);
    total.value = Number(res.total || 0);
  } catch (e) {
    error.value = errorMessage(e, t('mxapi_client_err_load'));
  } finally {
    loading.value = false;
  }
}

function onPage(event) {
  first.value = event.first;
  load();
}

function askRevoke(event, message, action) {
  confirm.require({
    target: event.currentTarget,
    message,
    acceptLabel: t('mxapi_token_revoke'),
    rejectLabel: t('mxapi_cancel'),
    acceptProps: { severity: 'danger' },
    accept: async () => {
      try {
        await action();
        emit('revoked');
      } catch (e) {
        error.value = errorMessage(e, t('mxapi_token_err_nf'));
      }
    },
  });
}

onMounted(load);
</script>

<template>
  <section class="mxapi-tokens">
    <div class="mxapi-tokens-head">
      <h3>{{ t('mxapi_token_title') }}</h3>
      <Button
        :label="t('mxapi_token_revoke_all')"
        severity="danger"
        outlined
        size="small"
        :disabled="!total"
        @click="askRevoke($event, t('mxapi_token_revoke_all_confirm'), () => TokenApi.revokeAll(userId))"
      />
    </div>

    <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>

    <div class="mxapi-tokens-scroll">
      <DataTable
        :value="tokens"
        :loading="loading"
        data-key="id"
        size="small"
        lazy
        :paginator="total > LIMIT"
        :rows="LIMIT"
        :first="first"
        :total-records="total"
        @page="onPage"
      >
        <template #empty>{{ t('mxapi_token_err_nf') }}</template>
        <Column field="source" :header="t('mxapi_token_source')" />
        <Column field="scopes_text" :header="t('mxapi_client_scopes')" />
        <Column field="ip" :header="t('mxapi_token_ip')" />
        <Column field="createdon_text" :header="t('mxapi_client_createdon')" />
        <Column field="last_usedon_text" :header="t('mxapi_token_last_used')" />
        <Column field="expireson_text" :header="t('mxapi_token_expires')" />
        <Column>
          <template #body="{ data }">
            <Button
              icon="pi pi-times"
              severity="danger"
              text
              :aria-label="t('mxapi_token_revoke')"
              :title="t('mxapi_token_revoke')"
              @click="askRevoke($event, t('mxapi_token_revoke_confirm'), () => TokenApi.revoke(userId, data.id))"
            />
          </template>
        </Column>
      </DataTable>
    </div>
  </section>
</template>

<style scoped>
.mxapi-tokens {
  margin-top: 1.5rem;
}

.mxapi-tokens-head {
  display: flex;
  gap: 1rem;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 0.5rem;
}

.mxapi-tokens-head h3 {
  margin: 0;
}

.mxapi-tokens-scroll {
  overflow-x: auto;
  max-width: 100%;
}
</style>
