/**
 * Login, registration, forgot-password and reset forms. All post to the JSON
 * API so validation errors render per-field without a page reload.
 */

import { post, ApiError } from './api.js';

export default function auth({ mode = 'login', appUrl = '' } = {}) {
    return {
        mode,
        appUrl,
        submitting: false,
        error: null,
        notice: null,
        fieldErrors: {},
        forgotMode: false,

        form: {
            name: '',
            email: '',
            password: '',
            password_confirmation: '',
        },

        async submit() {
            this.submitting = true;
            this.error = null;
            this.notice = null;
            this.fieldErrors = {};

            try {
                const payload =
                    this.mode === 'register'
                        ? { ...this.form }
                        : { email: this.form.email, password: this.form.password };

                const result = await post(`/auth/${this.mode}`, payload);

                // SMTP-configured installs require email verification first.
                if (result?.verification_required) {
                    this.notice = result.message;

                    return;
                }

                // The server set httpOnly cookies; a normal navigation picks
                // them up for the server-rendered library page.
                window.location.href = `${this.appUrl}/photos`;
            } catch (error) {
                if (error instanceof ApiError) {
                    this.error = error.message;
                    this.fieldErrors = error.errors || {};
                } else {
                    this.error = 'Something went wrong. Please try again.';
                }
            } finally {
                this.submitting = false;
            }
        },

        async submitForgot() {
            this.submitting = true;
            this.error = null;
            this.notice = null;

            try {
                const result = await post('/auth/forgot', { email: this.form.email });

                this.notice = result.message;
                this.forgotMode = false;
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Something went wrong. Please try again.';
            } finally {
                this.submitting = false;
            }
        },

        fieldError(field) {
            const messages = this.fieldErrors[field];

            return Array.isArray(messages) ? messages[0] : messages || null;
        },
    };
}

/** The /reset-password page (token arrives via the emailed link). */
export function resetForm({ token = '', appUrl = '' } = {}) {
    return {
        token,
        appUrl,
        password: '',
        password_confirmation: '',
        submitting: false,
        error: null,
        done: false,

        async submit() {
            this.submitting = true;
            this.error = null;

            try {
                await post('/auth/reset', {
                    token: this.token,
                    password: this.password,
                    password_confirmation: this.password_confirmation,
                });

                this.done = true;
            } catch (error) {
                this.error = error instanceof ApiError ? error.message : 'Something went wrong. Please try again.';
            } finally {
                this.submitting = false;
            }
        },
    };
}
