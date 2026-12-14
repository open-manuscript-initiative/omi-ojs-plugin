#!/usr/bin/env bash
set -euo pipefail

php "$(dirname "$0")/../../tests/html-reading-view.php"

php <<'PHP'
<?php

// The native SVG hook emits headers; keep CLI diagnostics buffered until its binary assertion finishes.
ob_start();
require 'tools/bootstrap.php';

// Check the actual checkout so a floating/wrong PKP ref cannot produce green
// evidence labelled as a different supported release.
$expectedTag = getenv('PKP_EXPECTED_VERSION');
if (!$expectedTag) {
    throw new RuntimeException('PKP_EXPECTED_VERSION must name the tested release tag.');
}
$expectedVersion = str_replace(['_', '-'], '.', $expectedTag);
$actualVersion = (string)simplexml_load_file('dbscripts/xml/version.xml')->release;
if ($actualVersion !== $expectedVersion) {
    throw new RuntimeException('PKP version mismatch: expected ' . $expectedVersion . ', got ' . $actualVersion);
}
echo 'Testing PKP release ' . $actualVersion . PHP_EOL;


// The PKP CLI bootstrap creates the application request and loads generic
// plugins from this OJS checkout, including the plugin copied in by the PKP CI action.
new \PKP\cliTool\CommandLineTool(['omi-plugin-compatibility-smoke']);

$pluginClass = \APP\plugins\generic\studioIntegration\StudioIntegrationPlugin::class;
$plugin = null;

foreach (\PKP\plugins\PluginRegistry::getPlugins('generic') as $candidate) {
    if ($candidate instanceof $pluginClass) {
        $plugin = $candidate;
        break;
    }
}

if (!($plugin instanceof $pluginClass)) {
    throw new RuntimeException('OJS did not discover and register the OMI Studio plugin.');
}

$expectedPluginPath = 'plugins/generic/studioIntegration';
if ($plugin->getPluginPath() !== $expectedPluginPath) {
    throw new RuntimeException('Unexpected OJS plugin path: ' . $plugin->getPluginPath());
}

// Do not preload helpers here: OJS must make them available through its own
// modern namespaced plugin discovery path, without relying on index.php.
$helperPrefix = '\\APP\\plugins\\generic\\studioIntegration\\classes\\';
foreach ([
    'Adapters\\Ojs35Adapter', 'Middleware\\EnsureCompleteInstallation',
    'Core\\Base64Url', 'Core\\LaunchToken',
    'Core\\ApiResponse', 'Core\\HtmlGalleyDocument',
    'Core\\PublicationArtifactDocument', 'Core\\WorkflowFileDocument',
    'Core\\WorkflowSnapshot', 'Core\\MetadataReconciliation',
    'Core\\StaticSvgDocument', 'Core\\JatsArticleImages', 'Core\\JatsImageDownload',
] as $helperName) {
    if (!class_exists($helperPrefix . $helperName)) {
        throw new RuntimeException('OJS plugin discovery missed helper: ' . $helperName);
    }
}

// Exercise the real native Installer code action for both descriptors, without
// running database migrations or changing the test journal's installed version.
$nativeInstaller = (new ReflectionClass(\APP\install\Install::class))->newInstanceWithoutConstructor();
foreach (['install.xml', 'upgrade.xml'] as $descriptor) {
    $xml = simplexml_load_file($plugin->getPluginPath() . '/' . $descriptor);
    $attributes = [];
    foreach ($xml->code->attributes() as $key => $value) $attributes[$key] = (string)$value;
    if (!$nativeInstaller->executeAction(['type' => 'code', 'file' => $attributes['file'], 'attr' => $attributes])) {
        throw new RuntimeException('Native installer rejected complete package: ' . $descriptor);
    }
}

// Exercise native PluginHelper extraction and FileManager copying as well as
// the standalone archive checks. No production/database version is modified.
$roundTripRoot = sys_get_temp_dir() . '/omi-pkp-package-' . bin2hex(random_bytes(8));
mkdir($roundTripRoot);
$fileManager = new \PKP\file\FileManager();
try {
    $archivePath = getenv('PKP_TEST_PACKAGE_ARCHIVE');
    if (!$archivePath || !is_file($archivePath)) {
        throw new RuntimeException('PKP_TEST_PACKAGE_ARCHIVE must identify the canonical release package');
    }
    $sourceRoot = $plugin->getPluginPath();
    $extractor = new ReflectionMethod(\PKP\plugins\PluginHelper::class, 'extractPlugin');
    $extractor->invoke(new \PKP\plugins\PluginHelper(), $archivePath, basename($archivePath), function (string $extracted) use ($fileManager, $roundTripRoot, $sourceRoot): void {
        // Verify the same canonical archive tested/published by release CI.
        \APP\plugins\generic\studioIntegration\PackageIntegrity::assertComplete($extracted);
        $copied = $roundTripRoot . '/installed';
        if (!$fileManager->copyDir($extracted, $copied)) throw new RuntimeException('Native plugin copy failed');
        \APP\plugins\generic\studioIntegration\PackageIntegrity::assertComplete($copied);
        echo "Native PKP extraction/copy preserved the complete release package.\n";
        $adapter = '/classes/Adapters/Ojs35Adapter.php';
        if (hash_file('sha256', $sourceRoot . $adapter) !== hash_file('sha256', $copied . $adapter)) {
            throw new RuntimeException('Native installation changed adapter bytes');
        }
        unlink($copied . $adapter);
        try {
            \APP\plugins\generic\studioIntegration\PackageIntegrity::assertComplete($copied);
            throw new LogicException('Incomplete native copy was accepted');
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(), 'classes/Adapters/Ojs35Adapter.php')) throw $e;
        }
    });
} finally {
    $fileManager->rmtree($roundTripRoot);
}

$pluginFiles = [
    'StudioIntegrationApiHandler.php' => \APP\plugins\generic\studioIntegration\StudioIntegrationApiHandler::class,
    'StudioIntegrationApiController.php' => \APP\plugins\generic\studioIntegration\StudioIntegrationApiController::class,
];

foreach ($pluginFiles as $file => $className) {
    $path = $plugin->getPluginPath() . '/' . $file;
    if (!is_file($path)) {
        throw new RuntimeException('Expected plugin integration file is missing: ' . $path);
    }
    require_once $path;
    if (!class_exists($className, false)) {
        throw new RuntimeException('PKP could not load integration class: ' . $className);
    }
}

// Exercise the actual PKP string-only middleware inspector on a routed request.
$controller = new \APP\plugins\generic\studioIntegration\StudioIntegrationApiController($plugin);
$router = app('router');
$router->group(['prefix' => '__omi_middleware_regression', 'middleware' => $controller->getRouteGroupMiddleware()], function () use ($router): void {
    $router->get('probe', static fn () => response()->json(['ok' => true]));
});
$request = \Illuminate\Http\Request::create('/__omi_middleware_regression/probe', 'GET');
$inspector = new class {
    use \PKP\middleware\traits\HasRequiredMiddleware;
    public function requiredMiddleware(): array { return [\PKP\middleware\HasContext::class]; }
};
if (!$inspector->hasRequiredMiddleware($request)) {
    throw new RuntimeException('Native PKP middleware inspection lost the journal context requirement');
}
$guard = app()->make(\APP\plugins\generic\studioIntegration\classes\Middleware\EnsureCompleteInstallation::class);
$passed = false;
$result = $guard->handle($request, function ($request) use (&$passed) {
    $passed = true;
    return response()->json(['healthy' => true]);
});
if (!$passed || $result->getStatusCode() !== 200) {
    throw new RuntimeException('Native registry/container middleware resolution rejected the complete plugin');
}
echo "Native PKP route middleware inspection and installation guard passed.\n";

require $plugin->getPluginPath() . '/.github/actions/issue-pdf-native.php';
require $plugin->getPluginPath() . '/.github/actions/jats-images-native.php';

echo "OJS discovered the plugin and loaded its integration classes successfully.\n";
ob_end_flush();
PHP
