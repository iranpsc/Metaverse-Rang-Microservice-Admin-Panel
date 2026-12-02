<template>
  <Modal
    :model-value="showModal && !tabBlocked"
    title="تمدید جلسه تایید"
    size="md"
    :z-index="100"
    :close-on-backdrop="false"
    :close-on-escape="false"
    @update:model-value="onDialogUpdate"
  >
    <div dir="rtl" class="relative space-y-5">
      <div
        v-if="store.confirming"
        class="absolute inset-0 z-10 flex items-center justify-center rounded-xl bg-slate-900/60 backdrop-blur-sm"
      >
        <Spinner size="lg" />
      </div>

      <Alert
        variant="warning"
        message="برای ادامه عملیات، مدت زمان جلسه و روش تایید را انتخاب کنید."
        :dismissible="false"
      />

      <template v-if="store.modalStep === 'duration'">
        <Input
          v-model.number="store.durationInput"
          label="مدت جلسه (دقیقه)"
          type="number"
          :min="5"
          :max="50"
          hint="بین ۵ تا ۵۰ دقیقه"
          required
        />
        <fieldset class="space-y-2" :disabled="store.sendingCode">
          <legend class="mb-2 text-sm font-medium">روش تایید</legend>
          <label class="flex items-center gap-2">
            <input v-model="store.verificationMethod" type="radio" name="verification-method" value="sms" />
            پیامک
          </label>
          <label class="flex items-center gap-2">
            <input
              v-model="store.verificationMethod"
              type="radio"
              name="verification-method"
              value="authenticator"
              :disabled="!store.authenticatorEnrolled"
            />
            برنامه رمزساز
          </label>
          <p v-if="!store.authenticatorEnrolled" class="text-sm text-secondary">
            برنامه رمزساز را می‌توانید در پروفایل فعال کنید.
          </p>
        </fieldset>
        <Alert v-if="store.codeError" variant="warning" :message="store.codeError" :dismissible="false" />

        <div class="flex justify-end gap-3">
          <Button variant="glass" rounded="full" :disabled="store.sendingCode" @click="store.closeModal">
            انصراف
          </Button>
          <Button
            variant="primary"
            rounded="full"
            :loading="store.sendingCode"
            @click="handleContinue"
          >
            {{ store.verificationMethod === 'sms' ? 'ارسال کد' : 'ادامه' }}
          </Button>
        </div>
      </template>

      <template v-else>
        <Alert
          variant="success"
          :message="store.verificationMethod === 'sms'
            ? 'کد تایید به شماره شما ارسال شد.'
            : 'کد شش‌رقمی فعلی را از برنامه رمزساز وارد کنید.'"
          :dismissible="false"
        />

        <div>
          <MaskedInput
            ref="maskedInputRef"
            v-model="verificationCode"
            label="کد تایید"
            :max-length="6"
            :error="store.codeError"
            :disabled="store.confirming"
            @complete="handleCodeComplete"
          />

          <div v-if="store.verificationMethod === 'sms' && store.resendCountdown > 0" class="mt-2 text-right">
            <p class="text-sm text-[var(--theme-text-secondary)]">
              ارسال مجدد تا {{ formatResendTime(store.resendCountdown) }}
            </p>
          </div>

          <div v-else-if="store.verificationMethod === 'sms'" class="mt-2 text-right">
            <button
              type="button"
              class="inline-flex items-center gap-2 text-sm text-primary-400 underline transition-colors hover:text-primary-300 disabled:cursor-not-allowed disabled:opacity-50"
              :disabled="store.sendingCode"
              @click="handleResendCode"
            >
              <Spinner v-if="store.sendingCode" size="sm" />
              <span>ارسال مجدد کد تایید</span>
            </button>
          </div>
        </div>

        <div class="flex justify-end gap-3">
          <Button variant="glass" rounded="full" :disabled="store.confirming" @click="store.modalStep = 'duration'">
            بازگشت
          </Button>
          <Button
            variant="primary"
            rounded="full"
            :loading="store.confirming"
            @click="handleConfirm"
          >
            تایید و تمدید جلسه
          </Button>
        </div>
      </template>
    </div>
  </Modal>
</template>

<script setup>
import { ref, watch, nextTick } from 'vue'
import { storeToRefs } from 'pinia'
import { Modal, Spinner, Alert, Input, Button, MaskedInput } from './ui'
import { usePhoneVerificationStore } from '../store/phoneVerificationStore'

defineProps({ tabBlocked: Boolean })

const store = usePhoneVerificationStore()
const { showModal } = storeToRefs(store)

const verificationCode = ref('')
const maskedInputRef = ref(null)

watch(showModal, async (visible) => {
  if (visible) {
    verificationCode.value = ''
    await nextTick()
    if (store.modalStep === 'code') {
      maskedInputRef.value?.focusFirstInput?.()
    }
  }
})

watch(verificationCode, (code) => {
  if (code && store.codeError) {
    store.codeError = ''
  }
})

const formatResendTime = (seconds) => {
  const mins = Math.floor(seconds / 60)
  const secs = seconds % 60
  return `${mins}:${secs.toString().padStart(2, '0')}`
}

const handleResendCode = async () => {
  const sent = await store.resendCode()

  if (sent) {
    verificationCode.value = ''
    await nextTick()
    maskedInputRef.value?.focusFirstInput?.()
  }
}

const handleContinue = async () => {
  const duration = Number(store.durationInput)

  if (!Number.isInteger(duration) || duration < 5 || duration > 50) {
    store.codeError = 'مدت جلسه باید بین ۵ تا ۵۰ دقیقه باشد'
    return
  }

  store.codeError = ''
  verificationCode.value = ''
  const useAuthenticator = store.verificationMethod === 'authenticator'
  if (useAuthenticator) store.modalStep = 'code'

  const sent = useAuthenticator || await store.sendCode()

  if (sent) {
    await nextTick()
    maskedInputRef.value?.focusFirstInput?.()
  }
}

const handleConfirm = () => submitCode(verificationCode.value)

const handleCodeComplete = (value) => submitCode(value)

const submitCode = async (code) => {
  if (store.confirming) return

  const confirmed = await store.confirmCode(code)
  if (!confirmed && code.length === 6 && showModal.value) {
    verificationCode.value = ''
    await nextTick()
    maskedInputRef.value?.focusFirstInput?.()
  }
}

const onDialogUpdate = (value) => {
  if (!value) {
    store.closeModal()
  }
}
</script>
