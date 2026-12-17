<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;

/**
 * The slug of a plugin becomes a path: PluginManager::header() checks it itself, so that a slug that reached the
 * plugins table some other way (an old row, an import, a bug elsewhere) never reads outside the plugins folder.
 */
final class PluginSlugPathTest extends AppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $plugins = $this->tmp . '/storage/plugins';
        mkdir($plugins . '/good-plugin', 0750, true);
        file_put_contents($plugins . '/good-plugin/good-plugin.php', "<?php\n/*\n * Plugin Name: Good plugin\n */\n");
        // Outside the plugins folder: what a slug with ../ would point to.
        mkdir($this->tmp . '/storage/outside', 0750, true);
        file_put_contents($this->tmp . '/storage/outside/outside.php', "<?php\n/*\n * Plugin Name: Outside\n */\n");
    }

    public function testAValidSlugStillGivesItsHeader(): void
    {
        $h = $this->app->plugins()->header('good-plugin');
        $this->assertNotNull($h);
        $this->assertSame('Good plugin', $h['name']);
    }

    public function testASlugThatLeavesThePluginsFolderGivesNothing(): void
    {
        foreach (['../outside', '..', 'good-plugin/../../outside', '/tmp', '', '.hidden', "good-plugin\0"] as $slug) {
            $this->assertNull($this->app->plugins()->header($slug), "slug «{$slug}»");
        }
    }

    public function testAnEnabledRowWithABadSlugIsNotLoaded(): void
    {
        $this->app->db()->insert('plugins', ['slug' => '../outside', 'name' => 'Outside', 'enabled' => 1, 'updated_at' => gmdate('c')]);
        $slugs = array_column($this->app->plugins()->enabled(), 'slug');
        $this->assertNotContains('../outside', $slugs);
    }
}
