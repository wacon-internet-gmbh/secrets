<?php

declare(strict_types=1);

namespace WACON\Secrets\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Fluid\Core\Rendering\RenderingContextFactory;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use WACON\Secrets\Controller\SecretsController;

/**
 * Checks the plugin configuration of ext_localconf.php
 */
final class BasicTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'wacon/secrets',
    ];

    #[Test]
    public function showPluginOnlyAllowsAskAndShowActions(): void
    {
        self::assertSame(['ask', 'show'], $this->getActions('Show'));
        self::assertSame(['ask', 'show'], $this->getNonCacheableActions('Show'));
    }

    #[Test]
    public function createPluginOnlyAllowsNewCreateAndListActions(): void
    {
        self::assertSame(['new', 'create', 'list'], $this->getActions('Create'));
        self::assertSame(['create', 'list'], $this->getNonCacheableActions('Create'));
    }

    #[Test]
    public function noPluginAllowsTheRemovedDeleteAction(): void
    {
        self::assertNotContains('delete', $this->getActions('Create'));
        self::assertNotContains('delete', $this->getActions('Show'));
    }

    #[Test]
    public function pluginsAreRegisteredAsContentElementsInPluginsGroup(): void
    {
        $items = [];
        foreach ($GLOBALS['TCA']['tt_content']['columns']['CType']['config']['items'] as $item) {
            $items[$item['value']] = $item;
        }

        foreach (['secrets_create' => 'secrets-plugin-create', 'secrets_show' => 'secrets-plugin-show'] as $cType => $icon) {
            self::assertArrayHasKey($cType, $items);
            self::assertSame('plugins', $items[$cType]['group']);
            self::assertSame($icon, $items[$cType]['icon']);
            self::assertStringStartsWith('LLL:EXT:secrets/', $items[$cType]['label']);
            self::assertStringStartsWith('LLL:EXT:secrets/', $items[$cType]['description']);
        }
    }

    #[Test]
    public function allFieldsInTcaShowitemExist(): void
    {
        $tca = $GLOBALS['TCA']['tx_secrets_domain_model_secrets'];
        $fields = array_filter(
            array_map('trim', explode(',', $tca['types']['1']['showitem'])),
            static fn(string $field): bool => $field !== '' && !str_starts_with($field, '--')
        );

        foreach ($fields as $field) {
            self::assertArrayHasKey($field, $tca['columns'], 'Field "' . $field . '" in showitem has no TCA column');
        }
    }

    #[Test]
    public function templatesCanBeParsed(): void
    {
        $files = glob(__DIR__ . '/../../Resources/Private/{Templates/Secrets,Partials,Partials/Secrets,Layouts}/*.html', GLOB_BRACE);
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $renderingContext = $this->get(RenderingContextFactory::class)->create();
            $renderingContext->getTemplateParser()->parse((string)file_get_contents($file), md5($file));
        }
    }

    #[Test]
    public function confirmationPageUsesPostFormInsteadOfLink(): void
    {
        $template = (string)file_get_contents(__DIR__ . '/../../Resources/Private/Templates/Secrets/Ask.html');
        $form = (string)file_get_contents(__DIR__ . '/../../Resources/Private/Partials/Secrets/RevealForm.html');

        self::assertStringContainsString('<f:render partial="Secrets/RevealForm"', $template);
        self::assertStringContainsString('<f:form action="show" method="post"', $form);
        self::assertStringNotContainsString('f:link.action', $template . $form);
    }

    #[Test]
    public function templatesContainNoInlineJavaScript(): void
    {
        foreach (glob(__DIR__ . '/../../Resources/Private/{Templates/Secrets,Partials,Partials/Secrets,Layouts}/*.html', GLOB_BRACE) as $file) {
            $template = (string)file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/<script|\son[a-z]+=/i', $template, basename($file) . ' contains inline JavaScript');
        }
    }

    private function getActions(string $plugin): array
    {
        return $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['extbase']['extensions']['Secrets']['plugins'][$plugin]['controllers'][SecretsController::class]['actions'] ?? [];
    }

    private function getNonCacheableActions(string $plugin): array
    {
        return $GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['extbase']['extensions']['Secrets']['plugins'][$plugin]['controllers'][SecretsController::class]['nonCacheableActions'] ?? [];
    }
}
