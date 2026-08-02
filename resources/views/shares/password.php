<?php
/**
 * @var array       $share
 * @var string|null $error
 */

use App\Core\Config;
use App\Core\View;
use App\Models\Share;

View::layout('layouts.app');

$title = 'Protected gallery · ' . Config::get('app.name');
?>
<main class="grid min-h-screen place-items-center px-4">
    <div class="w-full max-w-sm text-center">
        <div class="mx-auto mb-4 grid h-14 w-14 place-items-center rounded-2xl bg-ink-100 dark:bg-ink-900">
            <?= icon('lock', 'h-6 w-6 text-ink-500') ?>
        </div>
        <h1 class="text-xl font-semibold">This gallery is protected</h1>
        <p class="mt-1 text-sm text-ink-500">Enter the password you were given to view it.</p>

        <form method="post" action="<?= e(Share::url($share)) ?>" class="card mt-6 p-5 text-left">
            <?php if ($error !== null) : ?>
                <p class="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700" role="alert"><?= e($error) ?></p>
            <?php endif; ?>

            <label class="mb-1 block text-sm font-medium" for="password">Password</label>
            <input id="password" name="password" type="password" class="field" autofocus autocomplete="off" required>

            <button type="submit" class="btn-primary mt-4 w-full">View gallery</button>
        </form>
    </div>
</main>
