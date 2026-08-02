/**
 * Admin panel: dashboard stats, user management, audit log. All data comes
 * from /api/admin/*; the page shell only decides layout.
 */

import { get, post, patch, del, api, ApiError } from './api.js';
import { icon } from './icons.js';

export default function admin({ canAssignRoles = false, canSystem = false, selfId = 0 } = {}) {
    return {
        tab: 'overview',
        canAssignRoles,
        canSystem,
        selfId,

        // Inline SVG for the login success/failure markers in the dashboard.
        checkIcon: icon('circle-check', 'h-4 w-4'),
        xIcon: icon('circle-alert', 'h-4 w-4'),
        loading: true,
        error: null,
        notice: null,

        overview: null,

        users: [],
        usersTotal: 0,
        usersPage: 1,
        usersPerPage: 25,
        q: '',
        roleFilter: '',
        statusFilter: '',

        audit: [],
        auditPage: 1,
        auditAction: '',
        auditDone: false,

        roles: ['admin', 'photographer', 'business', 'customer', 'guest'],
        allRoles: ['super_admin', 'admin', 'photographer', 'business', 'customer', 'guest'],

        showCreate: false,
        createForm: { name: '', email: '', password: '', role: 'photographer', quota_gb: '' },
        creating: false,

        settings: null,
        savingGroup: null,
        testing: null,
        testResult: {},

        // ---- content moderation --------------------------------------------
        content: [],
        contentTotal: 0,
        contentPage: 1,
        contentPerPage: 30,
        contentQuery: '',
        contentTrashed: false,
        contentChosen: [],
        allAlbums: [],
        allShares: [],
        contentView: 'photos',

        init() {
            this.loadOverview();
            this.loadUsers();
        },

        setTab(tab) {
            this.tab = tab;
            this.error = null;

            if (tab === 'audit' && !this.audit.length) this.loadAudit(true);
            if (tab === 'settings' && !this.settings) this.loadSettings();
            if (tab === 'content' && !this.content.length) this.loadContent(1);
        },

        async loadContent(page = 1) {
            try {
                const params = new URLSearchParams({ page: String(page) });

                if (this.contentQuery.trim()) params.set('q', this.contentQuery.trim());
                if (this.contentTrashed) params.set('trashed', '1');

                const result = await get(`/admin/content?${params.toString()}`);

                this.content = result.photos;
                this.contentTotal = result.total;
                this.contentPage = result.page;
                this.contentPerPage = result.per_page;
                this.contentChosen = [];
            } catch (error) {
                this.fail(error, 'Could not load content.');
            }
        },

        get contentPages() {
            return Math.max(1, Math.ceil(this.contentTotal / this.contentPerPage));
        },

        toggleContent(publicId) {
            const index = this.contentChosen.indexOf(publicId);

            if (index >= 0) this.contentChosen.splice(index, 1);
            else this.contentChosen.push(publicId);
        },

        isContentChosen(publicId) {
            return this.contentChosen.includes(publicId);
        },

        toggleAllContent() {
            this.contentChosen = this.contentChosen.length === this.content.length
                ? []
                : this.content.map((photo) => photo.public_id);
        },

        async deleteChosenContent(permanent) {
            if (!this.contentChosen.length) return;

            const count = this.contentChosen.length;
            const warning = permanent
                ? `Permanently delete ${count} photo(s)? Files are removed from storage and this cannot be undone.`
                : `Move ${count} photo(s) to their owner's recycle bin?`;

            if (!confirm(warning)) return;

            try {
                const result = await post('/admin/content/delete', {
                    photo_ids: [...this.contentChosen],
                    permanent,
                });

                this.say(result.message);
                this.loadContent(this.contentPage);
                this.loadOverview();
            } catch (error) {
                this.fail(error, 'Could not delete the selected photos.');
            }
        },

        async loadAlbums() {
            try {
                const result = await get('/admin/albums');
                this.allAlbums = result.albums;
            } catch (error) {
                this.fail(error, 'Could not load albums.');
            }
        },

        async deleteAnyAlbum(album) {
            if (!confirm(`Delete album “${album.title}” (owner ${album.owner_email})? Its share links are revoked; the photos stay in the owner's library.`)) {
                return;
            }

            try {
                await del(`/admin/albums/${album.id}`);
                this.allAlbums = this.allAlbums.filter((a) => a.id !== album.id);
                this.say('Album deleted and its share links revoked.');
            } catch (error) {
                this.fail(error, 'Could not delete the album.');
            }
        },

        async loadShares() {
            try {
                const result = await get('/admin/shares');
                this.allShares = result.shares;
            } catch (error) {
                this.fail(error, 'Could not load share links.');
            }
        },

        async revokeAnyShare(share) {
            if (!confirm('Revoke this share link? Anyone holding it loses access immediately.')) return;

            try {
                await del(`/admin/shares/${share.id}`);
                const index = this.allShares.findIndex((s) => s.id === share.id);
                if (index >= 0) this.allShares[index] = { ...this.allShares[index], revoked: true };
                this.allShares = [...this.allShares];
                this.say('Share link revoked.');
            } catch (error) {
                this.fail(error, 'Could not revoke the link.');
            }
        },

        setContentView(view) {
            this.contentView = view;

            if (view === 'albums' && !this.allAlbums.length) this.loadAlbums();
            if (view === 'shares' && !this.allShares.length) this.loadShares();
        },

        // ---- settings ------------------------------------------------------
        async loadSettings() {
            try {
                const result = await get('/admin/settings');

                this.settings = result.settings;
            } catch (error) {
                this.fail(error, 'Could not load settings.');
            }
        },

        async saveSettings(group) {
            this.savingGroup = group;
            this.clearTest(group);

            try {
                const values = { ...this.settings[group] };

                // Computed/display-only keys never go back to the server.
                delete values.computed_redirect;
                Object.keys(values).forEach((key) => {
                    if (key.endsWith('_set')) delete values[key];
                });

                const result = await api('/admin/settings', {
                    method: 'PUT',
                    json: { group, values },
                });

                this.settings = result.settings;
                this.say(`${group} settings saved and live.`);
            } catch (error) {
                this.fail(error, 'Could not save the settings.');
            } finally {
                this.savingGroup = null;
            }
        },

        async testStorage() {
            this.testing = 'spaces';

            try {
                const result = await post('/admin/settings/test-storage', {});

                this.testResult.spaces = result;
            } catch (error) {
                this.testResult.spaces = { ok: false, error: error instanceof ApiError ? error.message : 'Test failed.' };
            } finally {
                this.testing = null;
            }
        },

        async testMail() {
            this.testing = 'mail';

            try {
                const result = await post('/admin/settings/test-mail', {});

                this.testResult.mail = result;
            } catch (error) {
                this.testResult.mail = { ok: false, error: error instanceof ApiError ? error.message : 'Test failed.' };
            } finally {
                this.testing = null;
            }
        },

        clearTest(group) {
            delete this.testResult[group];
        },

        // ---- overview ------------------------------------------------------
        async loadOverview() {
            this.loading = true;

            try {
                this.overview = await get('/admin/overview');
            } catch (error) {
                this.fail(error, 'Could not load the dashboard.');
            } finally {
                this.loading = false;
            }
        },

        // ---- users ---------------------------------------------------------
        usersQuery(page) {
            const params = new URLSearchParams();

            if (this.q.trim()) params.set('q', this.q.trim());
            if (this.roleFilter) params.set('role', this.roleFilter);
            if (this.statusFilter) params.set('status', this.statusFilter);
            params.set('page', String(page));

            return `?${params.toString()}`;
        },

        async loadUsers(page = 1) {
            try {
                const result = await get(`/admin/users${this.usersQuery(page)}`);

                this.users = result.users;
                this.usersTotal = result.total;
                this.usersPage = result.page;
                this.usersPerPage = result.per_page;
            } catch (error) {
                this.fail(error, 'Could not load users.');
            }
        },

        get usersPages() {
            return Math.max(1, Math.ceil(this.usersTotal / this.usersPerPage));
        },

        async createUser() {
            this.creating = true;
            this.error = null;

            try {
                const body = { ...this.createForm };

                if (body.quota_gb === '' || body.quota_gb === null) delete body.quota_gb;
                else body.quota_gb = Number(body.quota_gb);

                await post('/admin/users', body);

                this.showCreate = false;
                this.createForm = { name: '', email: '', password: '', role: 'photographer', quota_gb: '' };
                this.say('User created.');
                this.loadUsers(this.usersPage);
                this.loadOverview();
            } catch (error) {
                this.fail(error, 'Could not create the user.');
            } finally {
                this.creating = false;
            }
        },

        async toggleSuspend(user) {
            const next = user.status === 'suspended' ? 'active' : 'suspended';

            if (next === 'suspended' && !confirm(`Suspend ${user.email}? They are signed out everywhere immediately.`)) {
                return;
            }

            try {
                await patch(`/admin/users/${user.id}`, { status: next });
                this.say(next === 'suspended' ? 'Account suspended.' : 'Account reactivated.');
                this.loadUsers(this.usersPage);
            } catch (error) {
                this.fail(error, 'Could not change the account status.');
            }
        },

        async changeRole(user, role) {
            if (!role || role === user.role) return;

            try {
                await patch(`/admin/users/${user.id}`, { role });
                this.say(`Role changed to ${role}.`);
                this.loadUsers(this.usersPage);
            } catch (error) {
                this.fail(error, 'Could not change the role.');
                this.loadUsers(this.usersPage); // reset the select
            }
        },

        async editQuota(user) {
            const currentGb = user.storage_quota > 0 ? Math.round(user.storage_quota / 1024 ** 3) : 0;
            const answer = prompt(
                `Storage quota for ${user.email} in GB (0 = role default):`,
                String(currentGb),
            );

            if (answer === null) return;

            const quota = Number(answer);

            if (!Number.isFinite(quota) || quota < 0) {
                this.error = 'The quota must be a non-negative number of GB.';

                return;
            }

            try {
                await patch(`/admin/users/${user.id}`, { quota_gb: quota });
                this.say('Quota updated.');
                this.loadUsers(this.usersPage);
            } catch (error) {
                this.fail(error, 'Could not update the quota.');
            }
        },

        async resetPassword(user) {
            const password = prompt(
                `New password for ${user.email} (min 10 chars, letters + numbers). All their sessions will be signed out:`,
            );

            if (password === null || password === '') return;

            try {
                await post(`/admin/users/${user.id}/reset-password`, { password });
                this.say('Password reset and sessions revoked.');
            } catch (error) {
                this.fail(error, 'Could not reset the password.');
            }
        },

        async deleteUser(user) {
            if (!confirm(`Deactivate ${user.email}? Their sign-in stops working; their files are kept for now.`)) {
                return;
            }

            try {
                await del(`/admin/users/${user.id}`);
                this.say('Account deactivated.');
                this.loadUsers(this.usersPage);
                this.loadOverview();
            } catch (error) {
                this.fail(error, 'Could not deactivate the account.');
            }
        },

        // ---- audit ---------------------------------------------------------
        async loadAudit(reset = false) {
            if (reset) {
                this.audit = [];
                this.auditPage = 1;
                this.auditDone = false;
            }

            try {
                const params = new URLSearchParams({ page: String(this.auditPage) });

                if (this.auditAction.trim()) params.set('action', this.auditAction.trim());

                const result = await get(`/admin/audit?${params.toString()}`);

                this.audit = [...this.audit, ...result.events];
                this.auditDone = result.events.length < result.per_page;
                this.auditPage += 1;
            } catch (error) {
                this.fail(error, 'Could not load the audit log.');
            }
        },

        // ---- helpers -------------------------------------------------------
        say(message) {
            this.notice = message;
            this.error = null;
            setTimeout(() => {
                if (this.notice === message) this.notice = null;
            }, 4000);
        },

        fail(error, fallback) {
            this.error = error instanceof ApiError ? error.message : fallback;
            this.notice = null;
        },

        formatBytes(bytes) {
            if (!bytes) return '0 B';

            const units = ['B', 'KB', 'MB', 'GB', 'TB'];
            const exponent = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
            const value = bytes / 1024 ** exponent;

            return `${exponent === 0 ? value : value.toFixed(1)} ${units[exponent]}`;
        },

        formatDate(value) {
            if (!value) return '—';

            return new Date(String(value).replace(' ', 'T') + 'Z').toLocaleString();
        },

        metaText(meta) {
            if (!meta) return '';

            try {
                const parsed = typeof meta === 'string' ? JSON.parse(meta) : meta;

                return Object.entries(parsed)
                    .map(([key, value]) => `${key}=${Array.isArray(value) ? value.join('+') : value}`)
                    .join(' ');
            } catch {
                return String(meta);
            }
        },
    };
}
