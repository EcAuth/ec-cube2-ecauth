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

    public function testBundledFilesMatchManifest()
    {
        $manifest = $this->manifest();

        self::assertCount(2, $manifest['files']);
        foreach ($manifest['files'] as $file) {
            self::assertSame($file['sha256'], hash_file('sha256', self::ROOT.$file['file']), $file['file']);
            self::assertSame(basename($file['file']), $file['dist']);
        }
    }

    public function testCacheBusterMatchesManifest()
    {
        $manifest = $this->manifest();
        $hash = hash('sha256', implode('', array_column($manifest['files'], 'sha256')));

        self::assertSame($manifest['version'].'-'.substr($hash, 0, 12), \EcAuthLogin2::AUTH_JS_VERSION);
    }

    /**
     * 配置先と読み込む URL は別々に書いてあるので、片方だけ変えると 404 になる。
     */
    public function testUrlsPointToDeployedFiles()
    {
        $manifest = $this->manifest();
        $fileMap = \EcAuthLogin2::getFileMap();
        defined('PLUGIN_HTML_URLPATH') || define('PLUGIN_HTML_URLPATH', '/plugin/');
        $urls = array(
            'ecauth-auth.umd.js' => \EcAuthLogin2::getAuthJsUrl(),
            'ecauth-auth.css' => \EcAuthLogin2::getAuthCssUrl(),
        );

        foreach ($manifest['files'] as $file) {
            $dest = $fileMap[substr($file['file'], strlen('plugin/EcAuthLogin2/'))];

            self::assertStringStartsWith(
                str_replace('PLUGIN_HTML_REALDIR:', PLUGIN_HTML_URLPATH, $dest).'?v=',
                $urls[$file['dist']]
            );
        }
    }

    /**
     * 店舗のデザインは店ごとに違う。色や寸法は同梱したスタイルシートの部品に任せる。
     */
    public function testFrontTemplatesDoNotStyleInline()
    {
        $templates = glob(self::ROOT.'plugin/EcAuthLogin2/templates/front/*_passkey.tpl');

        self::assertCount(5, $templates);
        foreach ($templates as $template) {
            $source = (string) file_get_contents($template);

            self::assertStringNotContainsString(' style="', $source, basename($template));
            self::assertStringNotContainsString('<style', $source, basename($template));
            self::assertStringContainsString('ecauth-ui', $source, basename($template));
        }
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
     * @return array<string, mixed>
     */
    private function manifest()
    {
        return json_decode((string) file_get_contents(self::ROOT.'tools/auth-js.json'), true);
    }
}
