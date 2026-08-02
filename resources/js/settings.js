/**
 * The user's own settings page: profile, password, avatar, theme.
 */

import { get, patch, post, postForm, ApiError } from './api.js';

export default function settings() {
    return {
        user: null,
        loading: true,
        error: null,
        notice: null,

        profile: { name: '', bio: '', website: '' },
        savingProfile: false,

        password: { current_password: '', password: '', password_confirmation: '' },
        savingPassword: false,
        fieldErrors: {},

        uploadingAvatar: false,
        theme: localStorage.getItem('photosmv-theme') || 'system',

        async init() {
            try {
                const result = await get('/me');

                this.user = result.user;
                this.profile = {
                    name: result.user.name || '',
                    bio: result.user.bio || '',
                    website: result.user.website || '',
                };
            } catch {
                this.error = 'Could not load your profile.';
            } finally {
                this.loading = false;
            }
        },

        async saveProfile() {
            this.savingProfile = true;
            this.clearMessages();

            try {
                const result = await patch('/profile', { ...this.profile });

                this.user = result.user;
                this.say('Profile saved.');
            } catch (error) {
                this.fail(error, 'Could not save your profile.');
            } finally {
                this.savingProfile = false;
            }
        },

        async changePassword() {
            this.savingPassword = true;
            this.clearMessages();

            try {
                const result = await post('/profile/password', { ...this.password });

                this.password = { current_password: '', password: '', password_confirmation: '' };
                this.say(result.message || 'Password changed.');
            } catch (error) {
                this.fail(error, 'Could not change your password.');
            } finally {
                this.savingPassword = false;
            }
        },

        async uploadAvatar(event) {
            const file = event.target.files?.[0];

            if (!file) return;

            this.uploadingAvatar = true;
            this.clearMessages();

            try {
                const data = new FormData();
                data.append('avatar', file);

                const result = await postForm('/profile/avatar', data);

                this.user = result.user;
                this.say('Avatar updated.');
            } catch (error) {
                this.fail(error, 'Could not upload the avatar.');
            } finally {
                this.uploadingAvatar = false;
                event.target.value = '';
            }
        },

        setTheme(theme) {
            this.theme = theme;

            const dark =
                theme === 'dark' ||
                (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);

            document.documentElement.classList.toggle('dark', dark);
            localStorage.setItem('photosmv-theme', theme);

            // Best-effort server-side persistence for future sessions.
            patch('/profile', { theme }).catch(() => {});
        },

        say(message) {
            this.notice = message;
        },

        fail(error, fallback) {
            if (error instanceof ApiError) {
                this.error = error.message;
                this.fieldErrors = error.errors || {};
            } else {
                this.error = fallback;
            }
        },

        clearMessages() {
            this.error = null;
            this.notice = null;
            this.fieldErrors = {};
        },

        fieldError(field) {
            const messages = this.fieldErrors[field];

            return Array.isArray(messages) ? messages[0] : messages || null;
        },
    };
}
