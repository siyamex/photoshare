/**
 * Frontend entry point. Bundled by esbuild into public/assets/js/app.js.
 *
 * Everything is vendored: the Content-Security-Policy is script-src 'self',
 * so no CDN can be used.
 */

import Alpine from 'alpinejs';
import intersect from '@alpinejs/intersect';

import library from './library.js';
import auth, { resetForm } from './auth.js';
import share from './share.js';
import admin from './admin.js';
import settings from './settings.js';

window.Alpine = Alpine;

// x-intersect drives the infinite-scroll sentinel in library.php.
Alpine.plugin(intersect);

Alpine.data('library', library);
Alpine.data('auth', auth);
Alpine.data('resetForm', resetForm);
Alpine.data('share', share);
Alpine.data('admin', admin);
Alpine.data('settings', settings);

/**
 * Apply the stored theme before Alpine starts so there is no flash of the
 * wrong palette on load.
 */
(function applyTheme() {
    const stored = localStorage.getItem('photosmv-theme') || 'system';
    const dark =
        stored === 'dark' ||
        (stored === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);

    document.documentElement.classList.toggle('dark', dark);
})();

Alpine.start();
