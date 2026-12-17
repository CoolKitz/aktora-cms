<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Unit;

use Aktora\Wp\Permissions;
use PHPUnit\Framework\TestCase;

final class PluginPermissionsScanTest extends TestCase
{
    public function testAnalyzeFindsCallsHooksAndHosts(): void
    {
        $code = <<<'PHP'
<?php
// wp_mail('x') in a comment and https://comment.example are ignored
$obj->wp_mail('no');            // a method, not the function
Foo::header('no');
add_action("wp_ajax_nopriv_{$x}", 'cb');
add_filter('the_content', 'cb');
\wp_remote_get('https://API.Example.com:8443/v1?q=1');
$u = "http://cdn.example.net/x.js";
$ns = 'http://www.w3.org/2000/svg';
$ip = 'https://127.0.0.1/';
global $wpdb;
PHP;
        $r = Permissions::analyze($code);
        $this->assertSame(['public', 'visitors', 'network', 'database'], $r['permissions']);
        $this->assertSame(['api.example.com', 'cdn.example.net'], $r['hosts']);
    }

    public function testCleanHost(): void
    {
        $this->assertSame('api.example.com', Permissions::cleanHost(' https://API.example.com/path '));
        $this->assertSame('*.example.com', Permissions::cleanHost('*.example.com'));
        foreach (['localhost', '127.0.0.1', '127.1', 'example', 'a..b', '*.', '*.*.example.com', 'exa mple.com', 'foo.localhost', '-a.com'] as $bad) {
            $this->assertNull(Permissions::cleanHost($bad), $bad);
        }
    }

    public function testHostAllowed(): void
    {
        $this->assertTrue(Permissions::hostAllowed('api.example.com', ['api.example.com']));
        $this->assertTrue(Permissions::hostAllowed('API.example.com.', ['api.example.com']));
        $this->assertFalse(Permissions::hostAllowed('evilapi.example.com', ['api.example.com']));
        $this->assertTrue(Permissions::hostAllowed('a.b.example.com', ['*.example.com']));
        $this->assertFalse(Permissions::hostAllowed('example.com', ['*.example.com']), 'the wildcard is only for subdomains');
        $this->assertFalse(Permissions::hostAllowed('badexample.com', ['*.example.com']));
    }

    public function testHookPermissions(): void
    {
        $this->assertSame('visitors', Permissions::forHook('wp_ajax_nopriv_x'));
        $this->assertSame('visitors', Permissions::forHook('admin_post_nopriv_x'));
        $this->assertSame('admin', Permissions::forHook('wp_ajax_x'));
        $this->assertSame('public', Permissions::forHook('wp_footer'));
        $this->assertNull(Permissions::forHook('init'));
    }

    public function testFontsAndImagesWithPhpLikeBytesAreNotCode(): void
    {
        $dir = sys_get_temp_dir() . '/aktora-scan-' . bin2hex(random_bytes(4));
        mkdir($dir . '/assets', 0750, true);
        file_put_contents($dir . '/plugin.php', "<?php\n/* Plugin Name: X */\nadd_shortcode('x', fn() => 'x');\n");
        file_put_contents($dir . '/assets/font.woff2', "wOF2\x00\x01<?\x16]\x0b!garbage");
        file_put_contents($dir . '/assets/icon.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"></svg>');
        file_put_contents($dir . '/assets/hidden.txt', "<?php system('id');");
        $r = (new \Aktora\Wp\PluginScanner())->scan($dir);
        array_map('unlink', glob($dir . '/assets/*') ?: []);
        unlink($dir . '/plugin.php');
        rmdir($dir . '/assets');
        rmdir($dir);
        $this->assertSame(2, $r['files'], 'the PHP file and the .txt with real PHP; not the font nor the SVG');
        $this->assertSame(['assets/hidden.txt'], array_values(array_unique(array_column($r['blocked'], 'file'))), 'real PHP hidden in another extension still blocks');
    }

    public function testPluginScreensGetTheWordPressHookName(): void
    {
        $m = new \Aktora\Wp\AdminMenu();
        $m->addPage('Converto', 'Converto', 'manage_options', 'converto', null, null, 'converto');
        $m->addPage('Opzioni', 'Opzioni', 'manage_options', 'converto-opts', null, 'converto', 'converto');
        $m->addPage('Hello', 'Hello', 'manage_options', 'hello', null, 'options-general.php', 'hello');
        $m->addPage('Tool', 'Tool', 'manage_options', 'tool', null, 'tools.php', 'tool');
        $this->assertSame('toplevel_page_converto', $m->hookName('converto'));
        $this->assertSame('converto_page_converto-opts', $m->hookName('converto-opts'));
        $this->assertSame('settings_page_hello', $m->hookName('hello'));
        $this->assertSame('tools_page_tool', $m->hookName('tool'));
    }

    public function testExitAndDieEndOnlyThePluginsPart(): void
    {
        $out = (new \Aktora\Wp\PluginScanner())->transform('<?php if (!defined("A")) exit; die("x"); $a or exit(2); exit ;');
        $this->assertSame('<?php if (!defined("A")) \\aktora_exit(); \\aktora_exit("x"); $a or \\aktora_exit(2); \\aktora_exit() ;', $out);
    }
}
