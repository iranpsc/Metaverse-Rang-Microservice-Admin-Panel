import { CanceledError } from 'axios'
import { defineStore } from 'pinia'
import apiClient from '../utils/api'

const isProductionEnv = () => {
  const metaEnv = document.querySelector('meta[name="app-env"]')?.getAttribute('content')
  return metaEnv === 'production' || import.meta.env.MODE === 'production'
}

export const usePhoneVerificationStore = defineStore('phoneVerification', {
  state: () => ({
    verified: false,
    authenticatorEnrolled: false,
    verificationMethod: 'sms',
    remainingSeconds: 0,
    expiresAt: null,
    durationMinutes: null,
    showModal: false,
    modalStep: 'duration',
    durationInput: 15,
    sendingCode: false,
    confirming: false,
    codeError: '',
    resendCountdown: 0,
    pendingRetries: [],
    countdownTimer: null,
    resendCountdownTimer: null,
    statusPollTimer: null
  }),

  getters: {
    isProduction: () => isProductionEnv(),

    formattedRemaining(state) {
      if (!state.verified || state.remainingSeconds <= 0) {
        return null
      }

      const mins = Math.floor(state.remainingSeconds / 60)
      const secs = state.remainingSeconds % 60
      return `${mins}:${secs.toString().padStart(2, '0')}`
    }
  },

  actions: {
    applyStatus(data = {}) {
      this.verified = Boolean(data.verified)
      this.authenticatorEnrolled = Boolean(data.authenticator_enrolled)
      this.remainingSeconds = data.remaining_seconds ?? 0
      this.expiresAt = data.expires_at ?? null
      this.durationMinutes = data.duration_minutes ?? null
    },

    async fetchStatus() {
      try {
        const response = await apiClient.get('/phone-verification/status')
        if (response.data?.success) {
          this.applyStatus(response.data.data)
        }
      } catch (error) {
        console.error('Phone verification status error:', error)
      }
    },

    async endSession() {
      const response = await apiClient.delete('/phone-verification/session')
      this.applyStatus(response.data.data)
      this.stopLocalCountdown()
    },

    startLocalCountdown() {
      this.stopLocalCountdown()

      if (!this.isProduction || !this.verified) {
        return
      }

      this.countdownTimer = setInterval(() => {
        if (this.remainingSeconds > 0) {
          this.remainingSeconds -= 1
        }

        if (this.remainingSeconds <= 0) {
          this.verified = false
          this.stopLocalCountdown()
        }
      }, 1000)
    },

    stopLocalCountdown() {
      if (this.countdownTimer) {
        clearInterval(this.countdownTimer)
        this.countdownTimer = null
      }
    },

    startStatusPolling() {
      this.stopStatusPolling()

      if (!this.isProduction) {
        return
      }

      this.statusPollTimer = setInterval(() => {
        this.fetchStatus()
      }, 60000)
    },

    stopStatusPolling() {
      if (this.statusPollTimer) {
        clearInterval(this.statusPollTimer)
        this.statusPollTimer = null
      }
    },

    init() {
      if (!this.isProduction) {
        return
      }

      this.fetchStatus().then(() => {
        this.startLocalCountdown()
        this.startStatusPolling()
      })
    },

    resetModal() {
      this.modalStep = 'duration'
      this.verificationMethod = 'sms'
      this.durationInput = 15
      this.codeError = ''
      this.sendingCode = false
      this.confirming = false
      this.stopResendCountdown()
      this.resendCountdown = 0
    },

    startResendCountdown(seconds = 60) {
      this.stopResendCountdown()
      this.resendCountdown = seconds

      this.resendCountdownTimer = setInterval(() => {
        if (this.resendCountdown > 0) {
          this.resendCountdown -= 1
        }

        if (this.resendCountdown <= 0) {
          this.stopResendCountdown()
        }
      }, 1000)
    },

    stopResendCountdown() {
      if (this.resendCountdownTimer) {
        clearInterval(this.resendCountdownTimer)
        this.resendCountdownTimer = null
      }
    },

    openModal() {
      this.resetModal()
      this.showModal = true
      this.fetchStatus()
    },

    closeModal() {
      this.showModal = false
      this.resetModal()
      this.rejectPendingRetries(new CanceledError('Phone verification cancelled'))
    },

    enqueueRetry(retry) {
      this.pendingRetries.push(retry)

      if (!this.showModal) {
        this.openModal()
      }
    },

    rejectPendingRetries(error) {
      const queue = [...this.pendingRetries]
      this.pendingRetries = []
      queue.forEach(({ reject }) => reject(error))
    },

    async resolvePendingRetries() {
      const queue = [...this.pendingRetries]
      this.pendingRetries = []

      for (const { config, resolve, reject } of queue) {
        try {
          const response = await apiClient.request(config)
          resolve(response)
        } catch (error) {
          reject(error)
        }
      }
    },

    async sendCode() {
      this.codeError = ''

      try {
        this.sendingCode = true
        const response = await apiClient.post('/send-verification-sms')

        if (response.data?.success) {
          this.modalStep = 'code'
          this.startResendCountdown(response.data?.data?.resend_available_in ?? 60)
          return true
        }

        this.codeError = response.data?.message || 'خطا در ارسال کد تایید'
        return false
      } catch (error) {
        const remaining = error.response?.data?.data?.resend_available_in

        if (remaining) {
          this.startResendCountdown(remaining)
        }

        this.codeError = error.response?.data?.message || 'خطا در ارسال کد تایید'
        return false
      } finally {
        this.sendingCode = false
      }
    },

    async resendCode() {
      if (this.resendCountdown > 0 || this.sendingCode) {
        return false
      }

      const sent = await this.sendCode()

      if (sent) {
        this.codeError = ''
      }

      return sent
    },

    async confirmCode(code) {
      if (this.confirming) return false

      if (!code || code.length !== 6) {
        this.codeError = 'کد تایید را وارد کنید'
        return false
      }

      this.codeError = ''

      try {
        this.confirming = true
        const codeField = this.verificationMethod === 'authenticator'
          ? 'authenticator_code'
          : 'phone_verification'
        const response = await apiClient.post('/phone-verification/confirm', {
          method: this.verificationMethod,
          [codeField]: code,
          duration_minutes: Number(this.durationInput)
        })

        if (response.data?.success) {
          this.applyStatus(response.data.data)
          this.showModal = false
          this.resetModal()
          this.startLocalCountdown()
          await this.resolvePendingRetries()
          return true
        }

        this.codeError = response.data?.message || 'کد تایید صحیح نیست'
        return false
      } catch (error) {
        const errors = error.response?.data?.errors
        this.codeError = errors?.authenticator_code?.[0] || errors?.phone_verification?.[0]
          || errors?.duration_minutes?.[0] || error.response?.data?.message || 'کد تایید صحیح نیست'
        return false
      } finally {
        this.confirming = false
      }
    },

    destroy() {
      this.stopLocalCountdown()
      this.stopResendCountdown()
      this.stopStatusPolling()
      this.rejectPendingRetries(new Error('Phone verification store destroyed'))
    }
  }
})
