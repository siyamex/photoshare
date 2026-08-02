<?php
/**
 * @var int    $status
 * @var string $message
 */

use App\Core\Config;
use App\Core\View;

View::layout('layouts.app');

$appUrl = rtrim((string) Config::get('app.url', ''), '/');
$title  = $status . ' · ' . Config::get('app.name');

$headline = match ($status) {
    401     => 'Please sign in',
    403     => 'Not allowed',
    404     => 'Not found',
    405     => 'Method not allowed',
    413     => 'That file is too large',
    429     => 'Slow down a moment',
    default => 'Something went wrong',
};
?>
<main class="grid min-h-screen place-items-center px-4 text-center">
    <div class="max-w-md">
        <p class="text-6xl font-bold tracking-tight text-ink-300"><?= e((string) $status) ?></p>
        <h1 class="mt-4 text-2xl font-semibold"><?= e($headline) ?></h1>
        <p class="mt-2 text-sm text-ink-500"><?= e($message) ?></p>

        <div class="mt-8 flex justify-center gap-3">
            <a class="btn-primary" href="<?= e($appUrl) ?>/photos">Back to your photos</a>
            <?php if ($status === 401) : ?>
                <a class="btn-ghost border border-ink-200" href="<?= e($appUrl) ?>/login">Sign in</a>
            <?php endif; ?>
        </div>
    </div>
</main>
