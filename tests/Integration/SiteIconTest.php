<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Tests\Integration;

use Aktora\Tests\AppTestCase;
use Aktora\Users\Roles;

/** The icon of the public site, from an image of the media (0.44.0). */
final class SiteIconTest extends AppTestCase
{
    private function image(int $w, int $h): int
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, (int)imagecolorallocate($im, 108, 61, 240));
        $p = $this->tmp . '/logo.png';
        imagepng($im, $p);
        $r = $this->app->media()->store(['name' => 'logo.png', 'type' => 'image/png', 'tmp_name' => $p, 'error' => 0, 'size' => filesize($p)], null);
        return (int)$r['id'];
    }

    public function testIconSizesAndTags(): void
    {
        $this->assertSame(404, $this->get('/favicon.ico')->status(), 'no icon chosen: nothing');
        $id = $this->image(600, 400);
        $admin = $this->createUser(Roles::ADMIN, 'admin');
        $this->app->users()->update($admin, ['totp_enabled' => 1, 'totp_secret' => $this->app->crypto()->encrypt('X')]);
        $this->loginAs($admin, true);
        $r = $this->post('/admin/seo', ['site_icon' => (string)$id, 'org_type' => '', 'org_business_type' => 'LocalBusiness']);
        $this->assertSame((string)$id, $this->app->settings()->get('site_icon'), strip_tags($r->body()));
        $this->logout();

        foreach (['/favicon.ico' => 32, '/favicon-32.png' => 32, '/apple-touch-icon.png' => 180, '/icon-192.png' => 192] as $path => $size) {
            $res = $this->get($path);
            $this->assertSame(200, $res->status(), $path);
            $this->assertSame('image/png', $res->header('Content-Type'));
            $info = getimagesizefromstring($res->body());
            $this->assertSame([$size, $size], [$info[0], $info[1]], 'square, the image fitted inside');
        }
        $apple = imagecreatefromstring($this->get('/apple-touch-icon.png')->body());
        $this->assertSame([255, 255, 255], array_values(array_slice(imagecolorsforindex($apple, imagecolorat($apple, 90, 5)), 0, 3)), 'iPhone icon on white');

        $this->app->pages()->create(['title' => 'Home', 'slug' => 'home', 'html' => '<p>ciao</p>', 'css' => '', 'js' => '', 'head' => '', 'status' => 'published', 'lang' => 'it'], null);
        $home = $this->get('/home')->body();
        $this->assertStringContainsString('<link rel="icon" type="image/png" sizes="32x32" href="/favicon-32.png?v=', $home);
        $this->assertStringContainsString('<link rel="apple-touch-icon" href="/apple-touch-icon.png?v=', $home);

        $this->app->pages()->create(['title' => 'Sua', 'slug' => 'sua', 'html' => '<p>x</p>', 'css' => '', 'js' => '', 'head' => '<link rel="icon" href="/mia.png">', 'status' => 'published', 'lang' => 'it'], null);
        $own = $this->get('/sua')->body();
        $this->assertStringNotContainsString('favicon-32.png', $own, 'an icon written by the author wins');
        $this->assertStringContainsString('apple-touch-icon.png', $own);
    }
}
