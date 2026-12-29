<?php
declare(strict_types=1);

// Exercise the plugin's own validators and persistence logic with an isolated settings store.
// Real Smarty, context and installation behaviour are covered by native-lifecycle.php.
namespace PKP\plugins {
    class GenericPlugin {
        public array $settings = [];
        public array $writes = [];
        public function getName(): string { return 'studioIntegration'; }
        public function getTemplateResource(string $path): string { return $path; }
        public function getSetting(int $id, string $key): mixed { return $this->settings[$id][$key] ?? null; }
        public function updateSetting(int $id, string $key, mixed $value, string $type): void {
            $this->writes[] = $key;
            $this->settings[$id][$key] = $value;
        }
    }
}
namespace PKP\form {
    class Form {
        public array $checks = [];
        private array $data = [];
        public function __construct(string $template) {}
        public function addCheck($check): void { $this->checks[] = $check; }
        public function setData($key, $value): void { $this->data[$key] = $value; }
        public function getData($key): mixed { return $this->data[$key] ?? null; }
        public function initData(): void {}
        public function execute(...$args) {}
        public function fetch($request, $template = null, $display = false) { return $this->data; }
    }
}
namespace PKP\form\validation {
    class FormValidatorPost {}
    class FormValidatorCSRF {}
    class FormValidatorCustom {
        public function __construct($form, public string $field, $type, $message, public \Closure $validator) {}
    }
}
namespace APP\template {
    class TemplateManager {
        public static function getManager($request): self { return new self(); }
        public function assign($key, $value): void {}
    }
}
namespace {
    use APP\plugins\generic\studioIntegration\StudioIntegrationPlugin;
    use APP\plugins\generic\studioIntegration\classes\StudioIntegrationSettingsForm;
    use PKP\form\validation\{FormValidatorPost, FormValidatorCSRF, FormValidatorCustom};
    require dirname(__DIR__) . '/StudioIntegrationPlugin.php';
    require_once dirname(__DIR__) . '/classes/StudioIntegrationSettingsForm.php';
    function check(bool $ok, string $message): void {
        if (!$ok) throw new RuntimeException($message);
    }
    $plugin = new StudioIntegrationPlugin();
    $form = new StudioIntegrationSettingsForm($plugin, 9);
    $checks = [];
    foreach ($form->checks as $check) {
        if ($check instanceof FormValidatorCustom) $checks[$check->field] = $check->validator;
    }
    check(in_array(FormValidatorCSRF::class, array_map(get_class(...), $form->checks), true), 'CSRF check missing');
    check(in_array(FormValidatorPost::class, array_map(get_class(...), $form->checks), true), 'POST check missing');
    foreach (['https://studio.example/sub/', 'http://localhost:3001', 'http://127.0.0.1:8080', 'http://[::1]'] as $url) {
        check($checks['studioUrl']($url), 'Valid base URL was rejected');
    }
    foreach (['', null, [], 'http://studio.example', 'https://user@studio.example',
        'https://studio.example/?q=a', 'https://studio.example/#top', 'ftp://studio.example'] as $url) {
        check(!$checks['studioUrl']($url), 'Invalid base URL was accepted');
    }
    check(!$checks['sharedSecret']('') && !$checks['sharedSecret']('short'), 'Missing initial secret');
    $secret = bin2hex(random_bytes(32));
    check($checks['sharedSecret']($secret), 'New secret rejected');
    $form->setData('sharedSecret', $secret);
    $form->setData('studioUrl', 'https://studio.example/work/');
    $form->setData('tokenTtl', 9999);
    $form->execute();
    check($plugin->getSetting(9, 'tokenTtl') === 300, 'Invalid TTL persisted');
    check($plugin->getSetting(9, 'studioUrl') === 'https://studio.example/work', 'Lost path prefix');
    $form->initData();
    check($form->getData('sharedSecret') === '', 'Saved key returned');
    check($checks['sharedSecret']('') && !$checks['sharedSecret']('short'), 'Bad replacement policy');
    $plugin->writes = [];
    $form->execute();
    check(!in_array('sharedSecret', $plugin->writes, true) && $plugin->getSetting(9, 'sharedSecret') === $secret, 'Blank input changed stored key');
    $form->setData('sharedSecret', 'invalid');
    check($form->fetch(null)['sharedSecret'] === '', 'Failed submission reflected a secret');
    $next = bin2hex(random_bytes(32));
    $form->setData('sharedSecret', $next);
    $form->execute();
    check($plugin->getSetting(9, 'sharedSecret') === $next && !$plugin->getSetting(10, 'sharedSecret'), 'Rotation crossed contexts');
    echo "Settings, URL policy, blank input, rotation and redaction passed.\n";
}
