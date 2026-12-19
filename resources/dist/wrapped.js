/*
 * Laravel Wrapped page: builds the snapshot one section per request and
 * plays the story. Plain ES2020, no build step, no inline code (the page
 * has a strict Content-Security-Policy).
 */
(() => {
    'use strict';

    const SLIDE_SECONDS = 6;
    const STORE_HIDDEN = 'wrapped.hiddenSlides';
    const STORE_FLAGS = 'wrapped.hide';

    const data = JSON.parse(document.getElementById('wrapped-data')?.textContent || '{}');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const $ = (selector, root = document) => root.querySelector(selector);
    const $$ = (selector, root = document) => Array.from(root.querySelectorAll(selector));

    const readList = (key) => {
        try {
            const value = JSON.parse(localStorage.getItem(key) || '[]');
            return Array.isArray(value) ? value.filter((item) => typeof item === 'string') : [];
        } catch {
            return [];
        }
    };

    const writeList = (key, list) => {
        try {
            localStorage.setItem(key, JSON.stringify(list));
        } catch {
            // Private browsing: the choice lasts for this page only.
        }
    };

    /* Privacy toggles: they reload the page with ?hide=..., so the server's
       story rules decide what is shown. */
    const syncFlags = () => {
        const stored = readList(STORE_FLAGS).sort().join(',');
        const current = [...(data.hide || [])].sort().join(',');
        const url = new URL(window.location.href);

        if (stored !== current && !url.searchParams.has('hide') && stored !== '') {
            url.searchParams.set('hide', stored);
            window.location.replace(url.toString());
            return true;
        }

        return false;
    };

    const bindFlags = () => {
        $$('[data-hide-flag]').forEach((input) => {
            input.addEventListener('change', () => {
                const flags = $$('[data-hide-flag]').filter((box) => box.checked).map((box) => box.dataset.hideFlag);
                writeList(STORE_FLAGS, flags);
                const url = new URL(window.location.href);

                if (flags.length > 0) {
                    url.searchParams.set('hide', flags.join(','));
                } else {
                    url.searchParams.delete('hide');
                }

                window.location.assign(url.toString());
            });
        });

        const panel = $('#privacy');
        const toggle = $('[data-action="privacy"]');

        toggle?.addEventListener('click', () => {
            const open = panel.hidden;
            panel.hidden = !open;
            toggle.setAttribute('aria-expanded', String(open));
        });
    };

    /* Building: one POST per section. */
    const build = async () => {
        const screen = $('[data-build]');
        const step = $('[data-build-step]');
        const fill = $('[data-build-fill]');
        const bar = $('[data-build-bar]');
        const error = $('[data-build-error]');
        const sections = data.sections || [];

        screen.hidden = false;
        $('[data-player]')?.setAttribute('hidden', '');

        for (let i = 0; i < sections.length; i++) {
            const id = sections[i];
            step.textContent = `${data.labels?.[id] || id} (${i + 1} of ${sections.length})`;

            try {
                const response = await fetch(data.buildUrl.replace('/build/xsection', `/build/${encodeURIComponent(id)}`), {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const result = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(result.message || `The server answered ${response.status}.`);
                }

                if (result.hint) {
                    error.hidden = false;
                    error.textContent = result.hint;
                }
            } catch (failure) {
                error.hidden = false;
                error.textContent = `${failure.message} You can also run: php artisan wrapped`;
                return;
            }

            fill.style.width = `${Math.round(((i + 1) / sections.length) * 100)}%`;
            bar.setAttribute('aria-valuenow', String(i + 1));
        }

        step.textContent = 'Done';
        window.location.reload();
    };

    /* The story player. */
    const player = () => {
        const root = $('[data-player]');

        if (!root) {
            return;
        }

        const hidden = new Set(readList(STORE_HIDDEN));
        let slides = [];
        let index = 0;
        let timer = null;
        let paused = reducedMotion;
        let startedAt = 0;
        let elapsed = 0;

        const ticks = () => $$('[data-tick]', root);

        const visible = () => $$('[data-slide]', root).filter((slide) => !hidden.has(slide.dataset.slide));

        const refreshHidden = () => {
            const list = $('[data-hidden-list]');
            const box = $('[data-hidden-slides]');
            list.replaceChildren();

            hidden.forEach((id) => {
                const item = document.createElement('li');
                const restore = document.createElement('button');
                restore.type = 'button';
                restore.className = 'link';
                restore.textContent = `Show "${$(`[data-slide="${CSS.escape(id)}"] .slide__title`, root)?.textContent || id}" again`;
                restore.addEventListener('click', () => {
                    hidden.delete(id);
                    writeList(STORE_HIDDEN, [...hidden]);
                    layout();
                });
                item.append(restore);
                list.append(item);
            });

            box.hidden = hidden.size === 0;
        };

        const layout = () => {
            slides = visible();
            $$('[data-slide]', root).forEach((slide) => slide.classList.toggle('slide--hidden', hidden.has(slide.dataset.slide)));
            ticks().forEach((tick) => tick.classList.toggle('player__tick--hidden', hidden.has(tick.dataset.tick)));
            index = Math.min(index, Math.max(0, slides.length - 1));
            refreshHidden();
            show(index);
        };

        const schedule = () => {
            clearTimeout(timer);

            // The story stops on its last slide; "next" starts it again.
            if (paused || document.body.classList.contains('list-view') || index >= slides.length - 1) {
                return;
            }

            startedAt = performance.now();
            timer = setTimeout(() => go(1), SLIDE_SECONDS * 1000 - elapsed);
        };

        const show = (next) => {
            if (slides.length === 0) {
                return;
            }

            index = (next + slides.length) % slides.length;
            elapsed = 0;
            const id = slides[index].dataset.slide;

            $$('[data-slide]', root).forEach((slide) => slide.classList.toggle('slide--current', slide === slides[index]));

            let past = true;
            ticks().forEach((tick) => {
                const current = tick.dataset.tick === id;
                tick.classList.toggle('player__tick--done', past && !current);
                tick.classList.toggle('player__tick--current', current);
                tick.classList.toggle('player__tick--running', current && !paused);
                if (current) {
                    past = false;
                }
            });

            schedule();
        };

        const go = (step) => show(index + step);

        const setPaused = (value) => {
            if (value && !paused) {
                elapsed += performance.now() - startedAt;
            }

            paused = value;
            root.classList.toggle('player--paused', paused);
            $('[data-action="pause"]', root).textContent = paused ? 'Play' : 'Pause';
            ticks().forEach((tick) => tick.classList.toggle('player__tick--running', !paused && tick.classList.contains('player__tick--current')));
            schedule();
        };

        $('[data-action="back"]', root).addEventListener('click', () => go(-1));
        $('[data-action="next"]', root).addEventListener('click', () => go(1));
        $('[data-action="pause"]', root).addEventListener('click', () => setPaused(!paused));

        document.addEventListener('keydown', (event) => {
            const target = event.target;

            if (target instanceof HTMLInputElement || target instanceof HTMLSelectElement || target instanceof HTMLTextAreaElement) {
                return;
            }

            if (event.key === 'ArrowRight') {
                go(1);
            } else if (event.key === 'ArrowLeft') {
                go(-1);
            } else if (event.key === ' ') {
                event.preventDefault();
                setPaused(!paused);
            }
        });

        let touchX = null;
        root.addEventListener('touchstart', (event) => {
            touchX = event.touches[0]?.clientX ?? null;
        }, { passive: true });
        root.addEventListener('touchend', (event) => {
            const endX = event.changedTouches[0]?.clientX;

            if (touchX !== null && endX !== undefined && Math.abs(endX - touchX) > 50) {
                go(endX < touchX ? 1 : -1);
            }

            touchX = null;
        });

        $$('[data-hide-slide]', root).forEach((button) => {
            button.addEventListener('click', (event) => {
                event.stopPropagation();
                hidden.add(button.dataset.hideSlide);
                writeList(STORE_HIDDEN, [...hidden]);
                layout();
            });
        });

        $('[data-action="list"]')?.addEventListener('click', () => {
            document.body.classList.toggle('list-view');
            schedule();
        });

        if (reducedMotion) {
            document.body.classList.add('reduced-motion');
            root.classList.add('player--paused');
            $('[data-action="pause"]', root).textContent = 'Play';
        }

        layout();

        return { pause: () => setPaused(true) };
    };

    const say = (message) => {
        const status = $('[data-status]');

        if (status) {
            status.hidden = message === '';
            status.textContent = message;
        }
    };

    const wait = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

    /* SVG card → PNG. The fonts inside the SVG load after the image
       itself, so the image is decoded and given a moment before it is
       drawn; drawing at once can fall back to a system font. */
    const toPng = async (svg) => {
        const url = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml' }));

        try {
            const image = new Image();
            image.src = url;
            await image.decode();
            await wait(200);

            const canvas = document.createElement('canvas');
            canvas.width = image.naturalWidth;
            canvas.height = image.naturalHeight;
            canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);

            return await new Promise((resolve, reject) => {
                canvas.toBlob((png) => (png ? resolve(png) : reject(new Error('The browser could not make a PNG.'))), 'image/png');
            });
        } finally {
            URL.revokeObjectURL(url);
        }
    };

    /* Phones get the share sheet; computers, and phones that refuse to
       share, get a download. */
    const deliver = async (png, name) => {
        const file = new File([png], name, { type: 'image/png' });

        if (window.matchMedia('(pointer: coarse)').matches && navigator.canShare?.({ files: [file] })) {
            try {
                await navigator.share({ files: [file], title: document.title });
                return 'Card shared.';
            } catch (failure) {
                if (failure.name === 'AbortError') {
                    return '';
                }
                // Some browsers refuse to share after the wait for the card.
            }
        }

        const link = document.createElement('a');
        link.href = URL.createObjectURL(png);
        link.download = name;
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(link.href), 60000);

        return `Card saved as ${name}.`;
    };

    /* Share cards and "Copy summary". */
    const cards = (story) => {
        const select = $('[data-card-format]');
        const STORE_FORMAT = 'wrapped.cardFormat';

        if (select) {
            const saved = readList(STORE_FORMAT)[0];

            if (saved && Array.from(select.options).some((option) => option.value === saved)) {
                select.value = saved;
            }

            select.addEventListener('change', () => writeList(STORE_FORMAT, [select.value]));
        }

        $$('[data-share-card]').forEach((button) => {
            button.addEventListener('click', async (event) => {
                event.stopPropagation();
                story?.pause();

                const id = button.dataset.shareCard;
                const format = select?.value || 'story';
                const url = new URL(data.cardUrl.replace('/cards/xslide.svg', `/cards/${encodeURIComponent(id)}.svg`), window.location.href);
                url.searchParams.set('format', format);

                button.disabled = true;
                say('Drawing the card…');

                try {
                    const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'image/svg+xml' } });

                    if (!response.ok) {
                        throw new Error(`The server answered ${response.status}.`);
                    }

                    const png = await toPng(await response.text());
                    say(await deliver(png, `${data.file || 'wrapped'}-${id}-${format}.png`));
                } catch (failure) {
                    say(`The card could not be made. ${failure.message}`);
                } finally {
                    button.disabled = false;
                }
            });
        });

        $('[data-action="copy-summary"]')?.addEventListener('click', async () => {
            const box = $('[data-summary-text]');

            try {
                await navigator.clipboard.writeText(box.value);
                say('Summary copied.');
            } catch {
                // Over plain http on another address there is no clipboard.
                $('[data-summary-panel]').hidden = false;
                box.focus();
                box.select();
                say('Copy the summary from the box below.');
            }
        });
    };

    if (syncFlags()) {
        return;
    }

    bindFlags();
    $('[data-action="rebuild"]')?.addEventListener('click', build);

    if (data.building) {
        build();
    } else {
        cards(player());
    }
})();
