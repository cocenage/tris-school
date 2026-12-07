import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const sources = await Promise.all(['dock-reading-resume.js', 'dock-quick-actions.js', 'tris-haptics.js', 'dock-notifications.js']
    .map(name => readFile(new URL('../../resources/js/' + name, import.meta.url), 'utf8')));
const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width:390, height:844 } });
const articlePath = '/home/instructions/test-reader';
const origin = 'http://tris-resume.test';
const article = '<article data-tris-doc-reader="1"><h1>Тестовая инструкция</h1><div style="height:2200px"></div></article>';
let unreadRequests = 12;
let summaryStatus = 200;
const nav = user => '<nav data-dock-resume-user="' + user + '"><a href="/home/instructions" data-dock-quick="base-menu" id="base">База <span data-dock-reading-dot hidden>•</span></a><span data-tris-request-badge data-summary-url="/focus/notifications/summary" hidden></span></nav>'
    + '<div id="base-menu" data-dock-quick-menu hidden><a href="/home/instructions" role="menuitem" data-dock-reading-resume hidden>Продолжить чтение <small data-dock-reading-title></small></a><div data-dock-reading-divider hidden></div></div>';
await context.route(origin + '/**', async route => {
    const url = new URL(route.request().url());
    const idx = ['/assets/dock-reading-resume.js','/assets/dock-quick-actions.js','/assets/tris-haptics','/assets/dock-notifications.js'].indexOf(url.pathname);
    if (idx >= 0) return route.fulfill({ contentType:'text/javascript', body:sources[idx] });
    if (url.pathname === '/focus/notifications/summary') return route.fulfill({ status:summaryStatus, contentType:'application/json', body:JSON.stringify({requests:unreadRequests}) });
    const standalone = url.pathname.startsWith('/checks/control/focus-v2');
    const main = url.pathname === articlePath ? article : standalone ? '<div id="focus-v2-app">Контроль</div>' : '';
    await route.fulfill({ contentType:'text/html', body:'<!doctype html><meta charset="utf-8"><style>main{height:300px;overflow:auto}#base{display:block;width:60px;height:40px}#base-menu{position:fixed;z-index:65;background:white;padding:10px}</style>'
        + '<main>' + main + '</main>' + nav(url.searchParams.get('user') || '7')
        + '<script type="module">import {installDockReadingResume} from "/assets/dock-reading-resume.js";import {installDockQuickActions} from "/assets/dock-quick-actions.js";import {installDockNotifications} from "/assets/dock-notifications.js";installDockReadingResume();installDockQuickActions();installDockNotifications();window.ready=true;</script>' });
});
try {
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.goto(origin + articlePath);
    await page.waitForFunction(() => window.ready);
    const positions = await page.evaluate(async () => {
        const { dockQuickLeft } = await import('/assets/dock-quick-actions.js');
        return [
            dockQuickLeft({left:20,right:64},160,390),
            dockQuickLeft({left:173,right:217},160,390),
            dockQuickLeft({left:326,right:370},160,390),
            dockQuickLeft({left:-12,right:32},160,390),
            dockQuickLeft({left:365,right:410},160,390),
            dockQuickLeft({left:173,right:217},374,390),
        ];
    });
    assert.deepEqual(positions,[20,115,210,8,222,8]);
    await page.locator('main').evaluate(el => { el.scrollTop = 850; });
    await page.waitForFunction(() => JSON.parse(localStorage.getItem('tris.reading.v1.7') || 'null')?.top === 850);
    // Standalone Vue document has no Livewire object. Holding the dock and
    // choosing Resume must still restore the stored scroll position.
    await page.goto(origin + '/checks/control/focus-v2');
    await page.waitForFunction(() => window.ready);
    assert.equal(await page.locator('[data-dock-reading-dot]').isVisible(), true);
    await page.locator('#base').hover();
    await page.mouse.down();
    // Programmatic or inertial scrolling of the content must not cancel a dock hold.
    await page.locator('main').evaluate(el => el.dispatchEvent(new Event('scroll')));
    await page.locator('#base-menu').waitFor({state:'visible'});
    await page.mouse.up();
    // Android may dispatch contextmenu then pointercancel instead of pointerup.
    await page.evaluate(() => {
        document.querySelector('#base').dispatchEvent(new KeyboardEvent('keydown', {key:'Escape', bubbles:true}));
        const link = document.querySelector('#base');
        const init = {pointerId:72, pointerType:'touch', isPrimary:true, button:0, bubbles:true, cancelable:true};
        link.dispatchEvent(new PointerEvent('pointerdown', init));
        link.dispatchEvent(new PointerEvent('contextmenu', init));
        link.dispatchEvent(new PointerEvent('pointercancel', init));
    });
    await page.locator('#base-menu').waitFor({state:'visible'});
    await page.locator('[data-dock-reading-resume]').click();
    await page.waitForURL(origin + articlePath);
    await page.waitForFunction(() => document.querySelector('main').scrollTop === 850);
    // Simulate the documented Livewire navigation lifecycle without relying
    // on a second real account or database in this browser fixture.
    await page.evaluate(() => {
        document.dispatchEvent(new CustomEvent('livewire:navigating'));
        history.pushState({}, '', '/home');
        document.querySelector('main').innerHTML = '';
        document.dispatchEvent(new CustomEvent('livewire:navigated'));
    });
    assert.equal(await page.locator('[data-dock-reading-dot]').isVisible(), true);
    await page.evaluate(html => {
        document.dispatchEvent(new CustomEvent('livewire:navigating'));
        history.pushState({}, '', '/home/instructions/test-reader');
        document.querySelector('main').innerHTML = html;
        document.dispatchEvent(new CustomEvent('livewire:navigated'));
    }, article);
    await page.waitForFunction(() => document.querySelector('main').scrollTop === 850);
    await page.goto(origin + '/home?user=8');
    await page.waitForFunction(() => window.ready);
    assert.equal(await page.locator('[data-dock-reading-dot]').isVisible(), false);
    const badge = page.locator('[data-tris-request-badge]');
    await page.waitForFunction(() => document.querySelector('[data-tris-request-badge]')?.textContent === '9+');
    unreadRequests = 2;
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('tris-notifications-changed')));
    await page.waitForFunction(() => document.querySelector('[data-tris-request-badge]')?.textContent === '2');
    unreadRequests = 0;
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('tris-notifications-changed')));
    await badge.waitFor({state:'hidden'});
    unreadRequests = 1;
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('tris-notifications-changed')));
    await badge.waitFor({state:'visible'});
    summaryStatus = 403;
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('tris-notifications-changed')));
    await badge.waitFor({state:'hidden'});
    assert.deepEqual(errors, []);
    console.log('PASS dock notifications: server counter, read event, zero state and denied access');
    console.log('PASS dock Resume: standalone navigation, Livewire lifecycle and account isolation');
} finally {
    await context.close();
    await browser.close();
}
