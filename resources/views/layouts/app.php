<?php
/**
 * Base layout. Receives the rendered child template as $slot.
 *
 * @var string      $slot
 * @var string|null $title
 * @var string|null $apiBase
 * @var string|null $appUrl
 */

use App\Core\Config;

$appUrl  = $appUrl  ?? rtrim((string) Config::get('app.url', ''), '/');
$apiBase = $apiBase ?? $appUrl . '/api';
$title   = $title   ?? (string) Config::get('app.name', 'Photos.mv');
$locale  = (string) Config::get('app.locale', 'en');
?>
<!DOCTYPE html>
<html lang="<?= e($locale) ?>" dir="<?= $locale === 'dv' ? 'rtl' : 'ltr' ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?></title>
    <link rel="stylesheet" href="<?= e(asset('assets/css/app.css')) ?>">
    <?php
    // Favicon: the Lucide camera on the brand gradient, inlined as a data URI
    // so it costs no request and needs no binary asset in the repo.
    $favicon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">'
        . '<rect width="24" height="24" rx="5" fill="#17809d"/>'
        . '<g transform="translate(3.6 3.6) scale(0.7)" fill="none" stroke="#fff" stroke-width="2.4"'
        . ' stroke-linecap="round" stroke-linejoin="round">'
        . App\Support\Icon::paths('camera')
        . '</g></svg>';
    ?>
    <link rel="icon" href="data:image/svg+xml,<?= rawurlencode($favicon) ?>">
</head>
<body
    class="min-h-screen"
    data-api-base="<?= e($apiBase) ?>"
    data-app-url="<?= e($appUrl) ?>"
>
<?= $slot ?>

<script src="<?= e(asset('assets/js/app.js')) ?>" defer></script>
</body>
</html>
