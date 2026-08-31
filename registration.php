<?php

declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(ComponentRegistrar::MODULE, 'Ucp_Agent', __DIR__);

// Function library: composer installs load it via autoload.files; app/code
// installs only run this file, so require it here (guarded for both paths).
if (!function_exists('Ucp\Agent\Rfc9421\content_digest')) {
    // phpcs:ignore Magento2.Security.IncludeFile.FoundIncludeFile -- fixed-path function library; composer installs load it via autoload.files, this covers app/code installs.
    require __DIR__ . '/Lib/rfc9421.php';
}
