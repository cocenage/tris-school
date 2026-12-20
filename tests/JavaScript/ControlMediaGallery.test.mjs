import test from 'node:test';
import assert from 'node:assert/strict';
import { controlMediaGallery } from '../../resources/js/control-media-gallery.js';

globalThis.window = { location: new URL('https://academy.test/profile') };

test('download uses original not fallback preview and preserves authorization parameters', () => {
    const gallery = controlMediaGallery();
    gallery.items = [{ url: '/media/1?draft_id=12', fallbackUrl: '/media/1?thumbnail=1', kind: 'image' }, {url: '/media/2?download=0', kind:'video'}];
    gallery.index = 0;
    gallery.imageError({});
    assert.equal(gallery.displayUrl, '/media/1?thumbnail=1');
    assert.equal(gallery.current.url, '/media/1?draft_id=12');
    assert.equal(gallery.downloadUrl, 'https://academy.test/media/1?draft_id=12&download=1');
    gallery.step(1);
    assert.equal(gallery.displayUrl, '/media/2?download=0');
    assert.equal(gallery.downloadUrl, 'https://academy.test/media/2?download=1');
});

test('download refuses temporary, externally hosted and disabled media', () => {
    const gallery=controlMediaGallery();
    for (const item of [{url:'blob:https://academy.test/abc'}, {url:'https://outside.test/photo.jpg'}, {url:'/private', downloadable:'0'}]) {
        gallery.items = [item]; gallery.index=0;
        assert.equal(gallery.downloadUrl,'');
    }
});

test('toolbar and media interactions do not close viewer; backdrop tap does', () => {
    const gallery=controlMediaGallery();
    let closed=0;
    gallery.close=()=>closed++;
    gallery.$refs={viewer:{}};
    gallery.backdropClick({target:{closest:()=>false,matches:()=>false}});
    gallery.backdropClick({target:{closest:()=>true,matches:()=>true}});
    assert.equal(closed,0);
    gallery.backdropClick({target:{closest:()=>false,matches:()=>true}});
    assert.equal(closed,1);
});
