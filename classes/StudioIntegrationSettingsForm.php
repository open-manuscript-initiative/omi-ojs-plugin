<?php
namespace APP\plugins\generic\studioIntegration\classes;

use APP\plugins\generic\studioIntegration\StudioIntegrationPlugin;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorPost;
use PKP\form\validation\FormValidatorCustom;

class StudioIntegrationSettingsForm extends Form
{
    public function __construct(private StudioIntegrationPlugin $plugin, private int $contextId)
    {
        parent::__construct($plugin->getTemplateResource('settingsForm.tpl'));
        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
        $this->addCheck(new FormValidatorCustom(
            $this, 'studioUrl', 'required', 'plugins.generic.studioIntegration.settings.invalidUrl',
            static fn ($value) => StudioIntegrationPlugin::studioBaseUrl($value) !== ''
        ));
        $this->addCheck(new FormValidatorCustom(
            $this, 'sharedSecret', 'required', 'plugins.generic.studioIntegration.settings.invalidSecret',
            function ($value): bool {
                if ($value !== null && !is_string($value)) {
                    return false;
                }
                $secret = trim((string)$value);
                return $secret === ''
                    ? (string)$this->plugin->getSetting($this->contextId, 'sharedSecret') !== ''
                    : strlen($secret) >= 32;
            }
        ));
    }

    public function initData(): void
    {
        $this->setData('studioUrl', (string)$this->plugin->getSetting($this->contextId, 'studioUrl'));
        $this->setData('installationId', (string)$this->plugin->getSetting($this->contextId, 'installationId'));
        $this->setData('sharedSecret', '');
        $this->setData('tokenTtl', (int)($this->plugin->getSetting($this->contextId, 'tokenTtl') ?: 300));
        parent::initData();
    }

    public function fetch($request, $template = null, $display = false)
    {
        // Never put a previously saved or unsuccessfully posted secret in the HTML.
        $this->setData('sharedSecret', '');
        $templateMgr = \APP\template\TemplateManager::getManager($request);
        $templateMgr->assign('pluginName', $this->plugin->getName());
        return parent::fetch($request, $template, $display);
    }

    public function readInputData(): void
    {
        $this->readUserVars(['studioUrl', 'installationId', 'sharedSecret', 'tokenTtl']);
        parent::readInputData();
    }

    public function execute(...$functionArgs)
    {
        $studioUrl = StudioIntegrationPlugin::studioBaseUrl($this->getData('studioUrl'));
        $installationId = trim((string)$this->getData('installationId'));
        $sharedSecret = trim((string)$this->getData('sharedSecret'));
        $tokenTtl = (int)$this->getData('tokenTtl');
        if ($tokenTtl < 60 || $tokenTtl > 3600) {
            $tokenTtl = 300;
        }
        $this->plugin->updateSetting($this->contextId, 'studioUrl', $studioUrl, 'string');
        $this->plugin->updateSetting($this->contextId, 'installationId', $installationId, 'string');
        if ($sharedSecret !== '') {
            $this->plugin->updateSetting($this->contextId, 'sharedSecret', $sharedSecret, 'string');
        }
        $this->setData('sharedSecret', '');
        $this->plugin->updateSetting($this->contextId, 'tokenTtl', $tokenTtl, 'int');
        parent::execute(...$functionArgs);
    }
}
