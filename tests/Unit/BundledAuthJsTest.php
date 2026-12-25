<?php

namespace EcAuthLogin2\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * 同梱した auth-js、その出どころの記録、読み込む URL に付ける値が揃っていることを固定する。
 */
class BundledAuthJsTest extends TestCase
{
    private const ROOT = __DIR__.'/../../';

    public static function setUpBeforeClass(): void
    {
        require_once self::ROOT.'plugin/EcAuthLogin2/EcAuthLogin2.php';
    }

    public function testBundledFileMatchesManifest()
    {
        $manifest = $this->manifest();

        self::assertSame($manifest['sha256'], hash_file('sha256', self::ROOT.$manifest['file']));
    }

    public function testCacheBusterMatchesManifest()
    {
        $manifest = $this->manifest();

        self::assertSame(
            $manifest['version'].'-'.substr($manifest['sha256'], 0, 12),
            \EcAuthLogin2::AUTH_JS_VERSION
        );
    }

    /**
     * 配置先と読み込む URL は別々に書いてあるので、片方だけ変えると 404 になる。
     */
    public function testUrlPointsToDeployedFile()
    {
        $manifest = $this->manifest();
        $fileMap = \EcAuthLogin2::getFileMap();
        defined('PLUGIN_HTML_URLPATH') || define('PLUGIN_HTML_URLPATH', '/plugin/');

        $dest = $fileMap[substr($manifest['file'], strlen('plugin/EcAuthLogin2/'))];

        self::assertStringStartsWith(
            str_replace('PLUGIN_HTML_REALDIR:', PLUGIN_HTML_URLPATH, $dest).'?v=',
            \EcAuthLogin2::getAuthJsUrl()
        );
    }

    /**
     * 旧版のクラスがコンパイルしてプレースホルダが残っても、次の表示で URL になる。
     */
    public function testUrlIsResolvedOnEveryRequest()
    {
        defined('PLUGIN_HTML_URLPATH') || define('PLUGIN_HTML_URLPATH', '/plugin/');
        $source = (string) file_get_contents(
            self::ROOT.'plugin/EcAuthLogin2/templates/admin/plg_EcAuthLogin2_admin_login_passkey.tpl'
        );

        (new \EcAuthLogin2(array()))->outputfilterTransform($source, null, 'login_frame.tpl');

        self::assertStringContainsString('<script src="'.\EcAuthLogin2::getAuthJsUrl().'"></script>', $source);
    }

    /**
     * パスワードログインのプレースホルダを含まない画面でも置換する。
     */
    public function testUrlIsResolvedWithoutPasswordLoginPlaceholder()
    {
        defined('PLUGIN_HTML_URLPATH') || define('PLUGIN_HTML_URLPATH', '/plugin/');
        $source = \EcAuthLogin2::PLACEHOLDER_AUTH_JS_URL;

        (new \EcAuthLogin2(array()))->outputfilterTransform($source, null, 'site_frame.tpl');

        self::assertSame(\EcAuthLogin2::getAuthJsUrl(), $source);
    }

    public function testPluginDoesNotLoadFromCdn()
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            self::ROOT.'plugin/EcAuthLogin2',
            \FilesystemIterator::SKIP_DOTS
        ));
        $checked = 0;
        foreach ($files as $file) {
            if (in_array($file->getExtension(), array('php', 'tpl'), true)) {
                self::assertStringNotContainsString('cdn.ec-auth.io', file_get_contents($file->getPathname()));
                ++$checked;
            }
        }
        self::assertGreaterThan(10, $checked);
    }

    /**
     * @return array<string, string>
     */
    private function manifest()
    {
        return json_decode((string) file_get_contents(self::ROOT.'tools/auth-js.json'), true);
    }
}
