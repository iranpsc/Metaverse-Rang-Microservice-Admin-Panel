<template>
  <Card variant="glass" rounded="xl" padding="lg">
    <div class="space-y-4">
      <h2 class="text-lg font-semibold text-primary">برنامه رمزساز</h2>
      <p v-if="store.authenticatorEnrolled" class="text-sm text-secondary">
        برنامه رمزساز برای تایید جلسه فعال است.
      </p>
      <template v-else-if="qrCode">
        <p class="text-sm text-secondary">
          کد QR را در برنامه رمزساز اسکن کنید و کد شش‌رقمی را وارد کنید.
        </p>
        <img :src="qrCode" alt="کد QR راه‌اندازی برنامه رمزساز" width="200" height="200" />
        <MaskedInput
          ref="codeInput"
          v-model="code"
          label="کد برنامه رمزساز"
          :max-length="6"
          :error="error"
          :disabled="busy"
        />
        <div class="flex gap-3">
          <Button :loading="busy" :disabled="code.length !== 6" @click="confirmEnrollment">
            فعال‌سازی
          </Button>
          <Button variant="glass" :disabled="busy" @click="resetSetup">انصراف</Button>
        </div>
      </template>
      <template v-else>
        <p class="text-sm text-secondary">برای تایید جلسه می‌توانید از کد برنامه رمزساز استفاده کنید.</p>
        <Alert v-if="error" variant="warning" :message="error" :dismissible="false" />
        <Button :loading="busy" @click="beginEnrollment">راه‌اندازی برنامه رمزساز</Button>
      </template>
    </div>
  </Card>
</template>

<script setup>
import { isCancel } from 'axios'
import QRCode from 'qrcode'
import { nextTick, onMounted, ref, watch } from 'vue'
import { Alert, Button, Card, MaskedInput } from './ui'
import { usePhoneVerificationStore } from '../store/phoneVerificationStore'
import apiClient from '../utils/api'

const store = usePhoneVerificationStore()
const qrCode = ref('')
const code = ref('')
const codeInput = ref(null)
const error = ref('')
const busy = ref(false)

onMounted(() => store.fetchStatus())

watch(code, (value) => {
  if (value) error.value = ''
})

function resetSetup() {
  qrCode.value = ''
  code.value = ''
  error.value = ''
}

async function beginEnrollment() {
  if (busy.value) return

  error.value = ''
  busy.value = true

  try {
    const { data } = await apiClient.post('/profile/authenticator')
    qrCode.value = await QRCode.toDataURL(data.data.provisioning_uri, { width: 200 })
  } catch (failure) {
    if (!isCancel(failure)) {
      error.value = failure.response?.data?.message || 'راه‌اندازی برنامه رمزساز انجام نشد.'
    }
  } finally {
    busy.value = false
  }
}

async function confirmEnrollment() {
  if (busy.value || code.value.length !== 6) return

  error.value = ''
  busy.value = true

  try {
    await apiClient.post('/profile/authenticator/confirm', { authenticator_code: code.value })
    store.authenticatorEnrolled = true
    resetSetup()
  } catch (failure) {
    if (!isCancel(failure)) {
      error.value = failure.response?.data?.errors?.authenticator_code?.[0]
        || failure.response?.data?.message || 'فعال‌سازی برنامه رمزساز انجام نشد.'
      code.value = ''
    }
  } finally {
    busy.value = false
    if (qrCode.value) {
      await nextTick()
      codeInput.value?.focusFirstInput?.()
    }
  }
}
</script>
