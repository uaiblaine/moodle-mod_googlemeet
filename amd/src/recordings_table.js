// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Recordings list of the activity page: live filter bar, scroll to an anchor and the teacher row actions.
 *
 * Initialised from mod_googlemeet/recordingstable. The teacher strings arrive in the init call as
 * {{#quote}}-ed literals, so the template keeps owning their escaping.
 *
 * @module     mod_googlemeet/recordings_table
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {announce, focusOn, reloadWithFocus, restoreFocus} from 'mod_googlemeet/ui';

/** @var {number} Pause after the last keystroke before the search is submitted (ms). */
const SEARCH_DEBOUNCE_MS = 600;

/** @var {string} Phone breakpoint: the "Filters" panel starts collapsed below it. */
const PHONE_QUERY = '(max-width: 575.98px)';

/**
 * Live filter bar: search as you type, the "Filters" panel open by breakpoint, topic auto-submit.
 *
 * @param {number} cmid Course module id.
 * @returns {void}
 */
const initFilterBar = cmid => {
    const form = document.getElementById('googlemeet-filter-form-' + cmid);
    if (!form) {
        return;
    }
    const focuskey = 'mod_googlemeet_rq_focus_' + cmid;
    form.classList.add('googlemeet-filterbar-live');
    // The search runs as you type and Enter still submits: without a button nobody sees in the tab order.
    const submitbutton = form.querySelector('.googlemeet-filter-submit');
    if (submitbutton) {
        submitbutton.hidden = true;
    }

    // The "Filters" panel: open on desktop, collapsed on phones (the count badge shows what is active).
    const panel = form.querySelector('.googlemeet-filters-panel');
    const phone = window.matchMedia ? window.matchMedia(PHONE_QUERY) : null;
    const syncpanel = () => {
        if (panel && phone) {
            panel.open = !phone.matches;
        }
    };
    syncpanel();
    if (phone && phone.addEventListener) {
        phone.addEventListener('change', syncpanel);
    }

    const submitfilters = keepfocus => {
        if (keepfocus) {
            try {
                sessionStorage.setItem(focuskey, '1');
            } catch (e) {
                // Storage may be blocked; the search still works, only the caret is not restored.
            }
        }
        form.submit();
    };

    // Search as you type: lessons are filtered and paginated server-side, so submit after a pause.
    const input = form.querySelector('input[name="rq"]');
    if (input) {
        let timer = null;
        let submitted = input.value.trim();
        input.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(() => {
                const value = input.value.trim();
                if (value === submitted || value.length === 1) {
                    return;
                }
                submitted = value;
                submitfilters(true);
            }, SEARCH_DEBOUNCE_MS);
        });
        try {
            if (sessionStorage.getItem(focuskey)) {
                sessionStorage.removeItem(focuskey);
                input.focus();
                input.setSelectionRange(input.value.length, input.value.length);
            }
        } catch (e) {
            // Ignore storage failures.
        }
    }
    const topic = form.querySelector('select[name="topic"]');
    if (topic) {
        topic.addEventListener('change', () => {
            submitfilters(false);
        });
    }
};

/** @var {string} Where the focus goes when the row acted on is not on the page any more. */
const LIST_TITLE = '#googlemeet-recordings-title';

/**
 * Bring the anchor of the address into view: the list may still be growing when the browser goes to it.
 *
 * @returns {void}
 */
const revealAnchor = () => {
    const anchor = window.location.hash.substring(1);
    if (!anchor) {
        return;
    }
    const target = document.getElementById(anchor) || document.getElementById('googlemeet_recordings_table');
    if (target) {
        setTimeout(() => {
            target.scrollIntoView({block: 'center'});
        }, 80);
    }
    // Drop the anchor from the URL so a later manual refresh does not jump again.
    window.history.replaceState(null, '', window.location.pathname + window.location.search);
};

/**
 * Hide an element with an inline display none.
 *
 * @param {HTMLElement|null} element Element.
 * @returns {void}
 */
const hide = element => {
    if (element) {
        element.style.display = 'none';
    }
};

/**
 * Show an element hidden by {@see hide} by clearing the inline display.
 *
 * @param {HTMLElement|null} element Element.
 * @returns {void}
 */
const show = element => {
    if (element) {
        element.style.display = '';
    }
};

/**
 * Wire the teacher row actions: inline rename, show/hide, placement, restore, purge and trash.
 *
 * @param {number} cmid Course module id.
 * @param {Object} strings Lang strings, as recordingstable.mustache names them.
 * @returns {void}
 */
const initManagement = (cmid, strings) => {
    const status = document.querySelector('[data-region="recordings-status"]');

    /**
     * The "Actions" button of a recording, the control that stays when its menu closes.
     *
     * @param {string} recordingid Recording id.
     * @returns {string} CSS selector.
     */
    const actionsOf = recordingid => '#googlemeet-row-actions-' + recordingid;

    /**
     * Close the inline editor and show the title again.
     *
     * @param {HTMLElement} editor The editor.
     * @param {boolean} takefocus Give the focus to the title; false when it already went elsewhere.
     * @returns {void}
     */
    const closeRename = (editor, takefocus) => {
        const text = editor.parentElement.querySelector('.recording-name-text');
        editor.remove();
        show(text);
        if (takefocus && text) {
            focusOn(text, false);
        }
    };

    /**
     * Save the new name through the web service and update the row.
     *
     * The editor waits, unseen, until the answer: a refused name comes back with the text as it was typed.
     *
     * @param {HTMLElement} editor The editor.
     * @param {boolean} takefocus Give the focus to the title; false when it already went elsewhere.
     * @returns {void}
     */
    const saveRename = (editor, takefocus) => {
        const input = editor.querySelector('input');
        const text = editor.parentElement.querySelector('.recording-name-text');
        const name = input.value.trim();
        if (editor.hidden) {
            return;
        }
        if (name === '' || name === input.defaultValue) {
            if (name !== '' || !takefocus) {
                closeRename(editor, takefocus);
            }
            return;
        }

        const shown = text.textContent;
        const recordingid = editor.dataset.recordingid;
        const spinner = document.createElement('span');
        spinner.className = 'spinner-border spinner-border-sm googlemeet-wait-spinner';
        spinner.setAttribute('aria-hidden', 'true');
        editor.hidden = true;
        editor.after(spinner);
        text.textContent = name;
        show(text);
        if (takefocus) {
            focusOn(text, false);
        }
        announce(status, strings.saving);

        Ajax.call([{
            methodname: 'mod_googlemeet_recording_edit_name',
            args: {
                recordingid: recordingid,
                name: name,
                coursemoduleid: cmid,
            },
        }])[0].then(response => {
            text.textContent = response.displayname || response.name;
            text.setAttribute('title', response.name);
            text.setAttribute('data-originalname', response.name);
            document.querySelectorAll('.googlemeet-ai-edit-btn[data-id="' + recordingid + '"]').forEach(btn => {
                btn.setAttribute('data-recordingname', response.name);
            });
            editor.remove();
            spinner.remove();
            announce(status, strings.renamed);
            return response;
        }).catch(error => {
            spinner.remove();
            text.textContent = shown;
            hide(text);
            editor.hidden = false;
            announce(status, '');
            Notification.exception(error);
        });
    };

    /**
     * A small button of the inline editor.
     *
     * @param {string} label Text.
     * @param {string} style Bootstrap button class.
     * @param {Function} action Click handler.
     * @returns {HTMLButtonElement}
     */
    const renameButton = (label, style, action) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm ' + style;
        button.textContent = label;
        // Some browsers give a clicked button no focus: the field keeps it, so the click is not taken for leaving.
        button.addEventListener('mousedown', event => event.preventDefault());
        button.addEventListener('click', action);
        return button;
    };

    /**
     * Edit the title of a recording in its row.
     *
     * Tab goes from the field to Save and Cancel. Leaving the three with a changed name saves it, so nothing
     * typed is lost without a word; Cancel and Escape are the ways to discard, and a rename can be undone.
     *
     * @param {string} recordingid Recording id.
     * @returns {void}
     */
    const openRename = recordingid => {
        const row = document.getElementById('googlemeet-recording-' + recordingid);
        const card = row ? row.querySelector('.googlemeet-card-title') : null;
        const text = card ? card.querySelector('.recording-name-text') : null;
        if (!text || card.querySelector('.googlemeet-rename')) {
            return;
        }
        const originalname = text.getAttribute('data-originalname') || text.textContent.trim();

        const editor = document.createElement('span');
        editor.className = 'googlemeet-rename';
        editor.dataset.recordingid = recordingid;
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'form-control form-control-sm googlemeet-edit-input';
        input.setAttribute('aria-label', strings.renamelabel);
        input.defaultValue = originalname;
        editor.append(
            input,
            renameButton(strings.save, 'btn-primary', () => saveRename(editor, true)),
            renameButton(strings.cancel, 'btn-outline-secondary', () => closeRename(editor, true))
        );
        editor.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target === input && !event.isComposing) {
                event.preventDefault();
                saveRename(editor, true);
            } else if (event.key === 'Escape') {
                closeRename(editor, true);
            }
        });
        editor.addEventListener('focusout', () => {
            if (editor.hidden) {
                // It is being saved, and a refusal may bring it back before the question below is asked.
                return;
            }
            // Asked once the focus has moved. Going to another window is not leaving the editor.
            setTimeout(() => {
                if (editor.isConnected && document.hasFocus() && !editor.contains(document.activeElement)) {
                    saveRename(editor, false);
                }
            }, 0);
        });

        hide(text);
        text.after(editor);
        input.focus();
        input.select();
    };

    // Rename (from the row's Actions menu): edit the title inline in its row.
    document.querySelectorAll('.recordingeditname').forEach(button => {
        button.addEventListener('click', () => openRename(button.getAttribute('data-id')));
    });

    // Toggle visibility.
    document.querySelectorAll('.recordinghowhide').forEach(btn => {
        btn.addEventListener('click', () => {
            const recordingid = btn.getAttribute('data-id');
            const card = document.getElementById('googlemeet-recording-' + recordingid);
            const label = btn.querySelector('.googlemeet-action-label');
            const oldLabel = label ? label.textContent : '';

            btn.disabled = true;
            // The menu closed with this click; its button is what stays.
            const actions = document.querySelector(actionsOf(recordingid));
            if (actions) {
                focusOn(actions, false);
            }

            Ajax.call([{
                methodname: 'mod_googlemeet_showhide_recording',
                args: {
                    recordingid: recordingid,
                    coursemoduleid: cmid,
                },
            }])[0].then(response => {
                const visible = response.visible === true || response.visible === 1 ||
                    response.visible === '1' || response.visible === 'true';
                const visibilityLabel = btn.getAttribute(visible ? 'data-label-hide' : 'data-label-show');
                btn.disabled = false;
                if (visibilityLabel && label) {
                    label.textContent = visibilityLabel;
                }
                if (card) {
                    card.classList.toggle('googlemeet-recording-hidden', !visible);
                    card.querySelectorAll('[data-region="hidden-label"]').forEach(tag => {
                        tag.hidden = visible;
                    });
                }
                announce(status, visible ? strings.shown : strings.hidden);
                return response;
            }).catch(error => {
                Notification.exception(error);
                btn.disabled = false;
                if (label) {
                    label.textContent = oldLabel;
                }
            });
        });
    });

    /** @var {string} The trash, as a control. */
    const trash = '.googlemeet-recordings-trash > summary';

    // Placement: the row moves between the class recordings and the other videos, so reload to redraw both lists.
    document.querySelectorAll('.googlemeet-recording-placement').forEach(btn => {
        btn.addEventListener('click', () => {
            btn.disabled = true;
            Ajax.call([{
                methodname: 'mod_googlemeet_set_recording_placement',
                args: {
                    coursemoduleid: cmid,
                    recordingid: btn.getAttribute('data-id'),
                    placement: btn.getAttribute('data-placement'),
                },
            }])[0].then(() => {
                reloadWithFocus([actionsOf(btn.getAttribute('data-id')), LIST_TITLE]);
                return true;
            }).catch(ex => {
                btn.disabled = false;
                Notification.exception(ex);
            });
        });
    });

    document.querySelectorAll('.googlemeet-restore-recording').forEach(btn => {
        btn.addEventListener('click', () => {
            btn.disabled = true;
            Ajax.call([{
                methodname: 'mod_googlemeet_restore_recording',
                args: {
                    recordingid: btn.getAttribute('data-id'),
                    coursemoduleid: cmid,
                },
            }])[0].then(() => {
                reloadWithFocus([actionsOf(btn.getAttribute('data-id')), LIST_TITLE]);
                return true;
            }).catch(ex => {
                btn.disabled = false;
                Notification.exception(ex);
            });
        });
    });

    /**
     * Confirm, then call a destructive web service and reload on success.
     *
     * @param {string} selector Button selector.
     * @param {string} methodname Web service.
     * @param {string} title Dialogue title.
     * @param {string} question Dialogue question.
     * @param {string} savelabel Confirm button label.
     * @returns {void}
     */
    const bindConfirmedAction = (selector, methodname, title, question, savelabel) => {
        document.querySelectorAll(selector).forEach(btn => {
            btn.addEventListener('click', () => {
                // A rejection before the confirmation is the dialogue being cancelled: nothing to report.
                let confirmed = false;
                Notification.saveCancelPromise(title, question, savelabel, {triggerElement: btn}).then(() => {
                    confirmed = true;
                    btn.disabled = true;
                    return Ajax.call([{
                        methodname: methodname,
                        args: {
                            recordingid: btn.getAttribute('data-id'),
                            coursemoduleid: cmid,
                        },
                    }])[0];
                }).then(() => {
                    // The recording is gone from here: the trash is where it went, or where the others are.
                    reloadWithFocus([trash, LIST_TITLE]);
                    return true;
                }).catch(ex => {
                    if (confirmed) {
                        btn.disabled = false;
                        Notification.exception(ex);
                    }
                });
            });
        });
    };

    bindConfirmedAction('.googlemeet-purge-recording', 'mod_googlemeet_purge_recording',
        strings.purge, strings.purgeconfirm, strings.purge);
    bindConfirmedAction('.googlemeet-trash-recording', 'mod_googlemeet_trash_recording',
        strings.trash, strings.trashconfirm, strings.trash);
    bindConfirmedAction('.googlemeet-unlink-recording', 'mod_googlemeet_unlink_recording',
        strings.unlink, strings.unlinkconfirm, strings.unlink);
};

/**
 * Initialise the recordings list.
 *
 * @param {Object} config Configuration.
 * @param {number} config.cmid Course module id.
 * @param {boolean} config.canmanage The viewer gets the teacher row actions.
 * @param {Object} config.strings Lang strings of the teacher actions (empty for students).
 * @returns {void}
 */
export const init = ({cmid, canmanage, strings}) => {
    initFilterBar(cmid);
    revealAnchor();
    restoreFocus();

    if (canmanage) {
        initManagement(cmid, strings || {});
    }
};
