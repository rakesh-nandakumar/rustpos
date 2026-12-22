            // ── Arrow keys in the modals ─────────────────────────────────
            // Every modal of the till, in both layouts, works from the
            // keyboard: the arrows move between its buttons and fields, Enter
            // presses the one they are on, Escape closes it. A modal is an
            // element tagged data-kb-dialog or data-pos-modal. One with keys
            // of its own (a search list, the return form) takes them first:
            // a key already handled (defaultPrevented) is left alone.
            // Members of the POS terminal component.
            modalReturnTo: null,

            // The modal in front, or null.
            // Keyboard billing drives its own overlays (the lot picker, the
            // price editor…), so there only the shared dialogs count.
            openModal() {
                const layer = (el) => Number(getComputedStyle(el).zIndex) || 0;

                const top = [...document.querySelectorAll('[data-kb-dialog], [data-pos-modal]')]
                    .filter(kbIsVisible)
                    .reduce((best, el) => (! best || layer(el) >= layer(best) ? el : best), null);

                return this.keyboardMode && top && ! top.hasAttribute('data-kb-dialog') ? null : top;
            },

            // What the arrows walk. Not the corner ✕: Escape is that.
            modalControls(modal) {
                return [...modal.querySelectorAll('button, a[href], input:not([type="hidden"]), select, textarea')]
                    .filter((el) => kbIsVisible(el) && ! el.disabled && el.tabIndex >= 0 && el.getAttribute('aria-label') !== 'Close');
            },

            // Where a modal starts: the field it asks for, else its first
            // field, else its main button, else its first button (the safe
            // one, in the "are you sure?" modals).
            modalDefault(modal) {
                const controls = this.modalControls(modal);

                return controls.find((el) => el.hasAttribute('autofocus'))
                    ?? controls.find((el) => el.tagName !== 'BUTTON' && el.tagName !== 'A')
                    ?? controls.find((el) => el.hasAttribute('data-kb-primary'))
                    ?? controls[0]
                    ?? null;
            },

            // The control the arrow points at; with nothing that way, the
            // next (or previous) one in order, so any arrow switches between
            // two buttons however they are laid out.
            modalNeighbour(controls, from, key) {
                const box = from.getBoundingClientRect();
                const apart = (aStart, aEnd, bStart, bEnd) => Math.max(0, bStart - aEnd, aStart - bEnd);
                let best = null;

                for (const el of controls) {
                    if (el === from) continue;

                    const to = el.getBoundingClientRect();
                    const [gap, aside] = {
                        ArrowDown: [to.top - box.bottom, apart(box.left, box.right, to.left, to.right)],
                        ArrowUp: [box.top - to.bottom, apart(box.left, box.right, to.left, to.right)],
                        ArrowRight: [to.left - box.right, apart(box.top, box.bottom, to.top, to.bottom)],
                        ArrowLeft: [box.left - to.right, apart(box.top, box.bottom, to.top, to.bottom)],
                    }[key];

                    const sideways = key === 'ArrowRight' || key === 'ArrowLeft';
                    if (gap < -4 || (sideways && aside > 0)) continue;

                    const score = Math.max(0, gap) * 2 + aside;
                    if (! best || score < best.score - 1
                        || (Math.abs(score - best.score) <= 1 && el.hasAttribute('data-kb-primary'))) best = { el, score };
                }

                if (best) return best.el;

                const step = key === 'ArrowDown' || key === 'ArrowRight' ? 1 : -1;

                return controls[(controls.indexOf(from) + step + controls.length) % controls.length];
            },

            // Arrows and Enter while a modal is open. True when it took the key.
            modalKeys(e) {
                const arrow = ['ArrowDown', 'ArrowUp', 'ArrowRight', 'ArrowLeft'].includes(e.key);
                if (! arrow && e.key !== 'Enter') return false;
                if (e.defaultPrevented || e.isComposing || e.ctrlKey || e.altKey || e.metaKey || e.shiftKey) return false;

                const modal = this.openModal();
                if (! modal) return false;

                const active = document.activeElement;
                const controls = this.modalControls(modal);

                if (! modal.contains(active) || active === modal || ! controls.includes(active)) {
                    // Enter belongs to the corner ✕ when Tab has gone there,
                    // and to a search box behind that a scanner types into.
                    if (! arrow && (modal.contains(active) && active !== modal || kbIsTextEntry(active))) return false;

                    e.preventDefault();
                    this.modalDefault(modal)?.focus();

                    return true;
                }

                const type = active.tagName === 'INPUT' ? active.type : '';

                if (! arrow) {
                    if (kbIsTextEntry(active)) return false;

                    // The Enter that opened the modal, still held down, is
                    // not an answer to it.
                    if (e.repeat) e.preventDefault();
                    else if (type === 'checkbox' || type === 'radio') {
                        e.preventDefault();
                        active.click();
                    }

                    return true;
                }

                // Keys a control needs for itself: the caret in a text box,
                // the choices of a dropdown or radio group, the parts of a date.
                const sideways = e.key === 'ArrowLeft' || e.key === 'ArrowRight';
                if (active.tagName === 'TEXTAREA' || ['radio', 'date', 'time', 'datetime-local', 'month'].includes(type)) return false;
                // ↑ ↓ change the number in a number box.
                if (type === 'number' && ! sideways) return false;
                if (active.tagName === 'SELECT' ? ! sideways : sideways && kbIsTextEntry(active)) return false;

                e.preventDefault();
                const next = this.modalNeighbour(controls, active, e.key);
                next?.focus();
                if (next?.tagName === 'INPUT' && kbIsTextEntry(next)) next.select?.();

                return true;
            },

            // Touch layout: a modal that only asks a question has the
            // keyboard as soon as it opens, and gives it back when it closes.
            // Not under a finger. (Keyboard billing: kbRefocus().)
            get modalQuestion() {
                return [
                    this.exchangeCoverOpen ? this.exchangeCoverStep : 0, this.heldOpen,
                    this.confirmResumeId, this.confirmDiscardId, this.confirmClearCart,
                    this.lotPickerOpen && ! this.lotPickerLoading, this.tillClosedOpen, this.cmReceiptOpen,
                ].join(',');
            },

            modalTakeFocus() {
                if (this.keyboardMode || this.touchInput) {
                    this.modalReturnTo = null;
                    return;
                }

                const modal = this.openModal();
                const active = document.activeElement;

                if (! modal) {
                    if (! active || active === document.body) this.modalReturnTo?.focus?.({ preventScroll: true });
                    this.modalReturnTo = null;
                    return;
                }

                if (modal.contains(active)) return;
                const start = this.modalDefault(modal);
                if (start?.tagName !== 'BUTTON') return;

                if (active && active !== document.body) this.modalReturnTo ??= active;
                start.focus({ preventScroll: true });
            },
