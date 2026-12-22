// @vitest-environment jsdom
import { photo, response, button, quantity, edit, key, queue, mockDialogs } from './reviewFixtures';
import { describe, expect, it } from 'vitest';
import { flushPromises } from '@vue/test-utils';
import { nextTick } from 'vue';
import FacilitatorQueue from '@/views/Teams/FacilitatorQueue.vue';
import { useModalStore } from '@/stores/modal';

it('gives search focus on slash and suppresses review shortcuts while typing', async () => {
    const view = await queue();
    await key('/');
    expect(document.activeElement).toBe(view.get('#queue-search').element);
    await key('a');
    await key('r');
    await key('j');
    expect(axios.post).not.toHaveBeenCalled();
    await key('Escape');
    expect(view.get('#queue-search').element.value).toBe('');
});

it('keeps review shortcuts enabled after submitting the page jump form', async () => {
    const view = await queue();
    await view.get('[title="Jump to page"]').trigger('click');
    const page = view.get('#queue-page');
    page.element.focus();
    await page.setValue(2);
    await view.get('form').trigger('submit');
    await flushPromises();
    expect(view.text()).toContain('Photo #3');
    await key('k');
    expect(view.text()).toContain('Photo #4');
});

it('shows one compact editor at a time and retains edits when switching rows', async () => {
    const row = photo(1);
    row.new_tags.push(...photo(2).new_tags);
    axios.get.mockResolvedValueOnce(response(1, 42, [row]));
    const view = await queue();
    const rows = view.findAll('.compact-card');
    expect(rows).toHaveLength(2);
    expect(view.text()).not.toContain(' XP');
    await rows[0].get('[aria-label="Edit details"]').trigger('click');
    await rows[0].get('[aria-label="Increase quantity"]').trigger('click');
    expect(rows[0].text()).toContain(' XP');
    await rows[1].get('[aria-label="Edit details"]').trigger('click');
    expect(rows[0].text()).not.toContain(' XP');
    expect(rows[1].text()).toContain(' XP');
    expect(quantity(view)).toBe(3);
    const other = await queue(FacilitatorQueue);
    expect(other.find('.compact-card').exists()).toBe(false);
    expect(other.text()).toContain(' XP');
});

it('prioritizes closing a menu, then fitting the photo, then clearing the search', async () => {
    const view = await queue();
    const image = view.get('main img');
    Object.defineProperties(image.element, { naturalWidth: { value: 300 }, naturalHeight: { value: 400 } });
    await image.trigger('load');
    await view.get('[aria-label="Zoom in"]').trigger('click');
    await view.get('#queue-search').setValue('cup');
    await button(view, 'Filters').trigger('click');
    await key('Escape');
    expect(view.find('#filter-country_id').exists()).toBe(false);
    expect(view.get('[aria-label="Fit photo"]').text()).toBe('150%');
    await key('Escape');
    expect(view.get('[aria-label="Fit photo"]').text()).toBe('Fit');
    expect(view.get('#queue-search').element.value).toBe('cup');
    await key('Escape');
    expect(view.get('#queue-search').element.value).toBe('');
});

it('has one confirmed delete action shared with the keyboard shortcut', async () => {
    const view = await queue();
    const actions = view.get('[aria-label="Photo actions"]').findAll('button');
    expect(actions.map((action) => action.text())).toEqual([
        expect.stringContaining('Approve photo'),
        expect.stringContaining('Delete photo'),
        expect.stringContaining('Reset tags'),
    ]);
    window.confirm.mockReturnValueOnce(false);
    await button(view, 'Delete photo').trigger('click');
    expect(axios.post).not.toHaveBeenCalled();
    await key('d');
    expect(window.confirm).toHaveBeenCalledTimes(2);
    expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/destroy', { photoId: 1, revision: 'original' });
});

it('confirms Reset tags on R and leaves browser reload shortcuts alone', async () => {
    const view = await queue();
    expect(button(view, 'Reset tags').get('kbd').text()).toBe('R');
    for (const options of [{ ctrlKey: true }, { metaKey: true }, { repeat: true }]) await key('r', options);
    expect(window.confirm).not.toHaveBeenCalled();
    window.confirm.mockReturnValueOnce(false);
    await key('r');
    expect(window.confirm).toHaveBeenCalledWith('Reset all tags and return this photo to the untagged queue?');
    expect(axios.post).not.toHaveBeenCalled();
    await key('R');
    expect(axios.post).toHaveBeenCalledExactlyOnceWith('/api/admin/reset-tags', { photoId: 1, revision: 'original' });
});

describe('verification shortcuts', () => {
    mockDialogs();
    const magnifier = '[aria-label="Magnifier"]';

    it('shows the complete shortcut guide and keeps photo actions and navigation paused', async () => {
        const view = await queue();
        await edit(view);
        await key('?', { shiftKey: true });
        const dialog = view.get('dialog[open]');
        expect(dialog.text()).toContain('Keyboard shortcuts');
        const keys = dialog.findAll('kbd').map((cap) => cap.text());
        expect(keys).toEqual(
            expect.arrayContaining([
                '?',
                'Esc',
                'A',
                'D',
                'E',
                'R',
                'M',
                'Z',
                'Scroll',
                'Shift + Scroll',
                '/',
                'K',
                'J',
                'S',
                '→',
                '←',
                '↑',
                '↓',
                'Enter',
            ])
        );
        await dialog.trigger('pointerdown');
        for (const action of ['a', 'd', 'e', 'r', 'm', 's', 'k', 'ArrowRight', '/']) await key(action);
        await key('?', { repeat: true });
        expect(view.get('dialog').element.open).toBe(true);
        expect(view.get(magnifier).attributes('aria-pressed')).toBe('false');
        expect(window.confirm).not.toHaveBeenCalled();
        expect(axios.post).not.toHaveBeenCalled();
        await key('Escape');
        expect(view.find('dialog').exists()).toBe(false);
        expect(view.text()).toContain('Photo #1');
        expect(quantity(view)).toBe(5);
        await view.get('[aria-label="Keyboard shortcuts"]').trigger('click');
        await key('?');
        expect(view.find('dialog').exists()).toBe(false);
    });

    it('leaves text entry, popovers and other dialogs alone', async () => {
        const view = await queue();
        await key('/');
        await key('?');
        await key('m');
        expect(view.find('dialog').exists()).toBe(false);
        expect(view.get(magnifier).attributes('aria-pressed')).toBe('false');
        await key('Escape');
        await button(view, 'Filters').trigger('click');
        await key('?');
        expect(view.find('dialog').exists()).toBe(false);
        await key('Escape');
        useModalStore().show = true;
        await key('?');
        await key('m');
        expect(view.find('dialog').exists()).toBe(false);
        expect(view.get(magnifier).attributes('aria-pressed')).toBe('false');
    });

    it('routes wheel input to the active lens and leaves browser zoom and the underlying photo alone', async () => {
        const view = await queue();
        await view.get('main img').trigger('load');
        const viewport = view.get('.photo-viewport');
        const scroll = async (deltaY, options = {}) => {
            const event = new WheelEvent('wheel', { deltaY, cancelable: true, ...options });
            viewport.element.dispatchEvent(event);
            await nextTick();
            return event.defaultPrevented;
        };
        const fit = view.get('[aria-label="Fit photo"]');
        await scroll(-100);
        expect(fit.text()).toBe('120%');
        await key('m');
        const size = view.get('[aria-label="lens size"]');
        const zoom = view.get('[aria-label="lens zoom"]');
        expect(await scroll(-100)).toBe(true);
        expect(zoom.text()).toContain('2.5×');
        expect(size.text()).toContain('180px');
        expect(await scroll(0, { shiftKey: true, deltaX: -100 })).toBe(true);
        expect(size.text()).toContain('200px');
        expect(zoom.text()).toContain('2.5×');
        expect(await scroll(100, { ctrlKey: true })).toBe(false);
        expect(await scroll(100, { metaKey: true })).toBe(false);
        expect(await scroll(0, { deltaX: 100 })).toBe(false);
        expect(zoom.text()).toContain('2.5×');
        for (const delta of [100, -100]) {
            for (let i = 0; i < 15; i++) {
                await scroll(delta);
                await scroll(delta, { shiftKey: true });
            }
            expect(size.text()).toContain(delta > 0 ? '100px' : '320px');
            expect(zoom.text()).toContain(delta > 0 ? '1.5×' : '6×');
            expect(fit.text()).toBe('120%');
        }
        await key('m');
        await scroll(100);
        expect(fit.text()).toBe('Fit');
    });

    it('shares the magnifier toggle with M and Z and keeps independent lens settings across photos', async () => {
        const view = await queue();
        await key('m', { metaKey: true });
        await key('z', { ctrlKey: true });
        expect(view.get(magnifier).attributes('aria-pressed')).toBe('false');
        await key('m');
        expect(view.get(magnifier).attributes('aria-pressed')).toBe('true');
        await view.get('[aria-label="Increase lens size"]').trigger('click');
        await view.get('[aria-label="Increase lens zoom"]').trigger('click');
        await key('k');
        expect(view.text()).toContain('Photo #2');
        expect(view.get('[aria-label="lens size"]').text()).toContain('200px');
        expect(view.get('[aria-label="lens zoom"]').text()).toContain('2.5×');
        expect(view.get('[aria-label="Fit photo"]').text()).toBe('Fit');
        await view.get(magnifier).trigger('click');
        expect(view.find('[aria-label="lens size"]').exists()).toBe(false);
        await key('z');
        for (let i = 0; i < 10; i++) {
            await view.get('[aria-label="Decrease lens size"]').trigger('click');
            await view.get('[aria-label="Decrease lens zoom"]').trigger('click');
        }
        expect(view.get('[aria-label="lens size"]').text()).toContain('100px');
        expect(view.get('[aria-label="lens zoom"]').text()).toContain('1.5×');
        expect(axios.post).not.toHaveBeenCalled();
    });
});
