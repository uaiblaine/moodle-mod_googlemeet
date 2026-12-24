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
 * "Link a recording from Drive": the organiser chooses a session and the video of it.
 *
 * The dialogue stays open after a link, for the next class; the page is loaded again when it closes.
 *
 * @module     mod_googlemeet/link_recording
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Modal from 'core/modal';
import ModalEvents from 'core/modal_events';
import Notification from 'core/notification';
import Pending from 'core/pending';
import Templates from 'core/templates';
import {getStrings} from 'core/str';
import {announce, focusOn, reloadWithFocus} from 'mod_googlemeet/ui';

/** @var {number} Pause after the last keystroke before Google Drive is searched (ms). */
const SEARCH_DEBOUNCE_MS = 600;

/** @var {string} Where the focus goes after the reload when the recording linked is not on the page shown. */
const LIST_TITLE = '#googlemeet-recordings-title';

/**
 * Put a message in one of the dialogue's live regions, as an alert box; an empty one clears it.
 *
 * @param {HTMLElement} region Region.
 * @param {string} message Plain text.
 * @param {string} style Bootstrap alert class.
 * @returns {void}
 */
const showBox = (region, message, style) => {
    if (message === '') {
        region.replaceChildren();
        return;
    }
    const box = document.createElement('div');
    box.className = 'alert ' + style;
    box.textContent = message;
    region.replaceChildren(box);
};

/**
 * Run the dialogue.
 *
 * @param {number} cmid Course module id.
 * @param {HTMLElement} body The dialogue's body.
 * @param {HTMLButtonElement} submit The button that links the chosen video.
 * @param {string} searching Text shown while Google Drive is searched.
 * @returns {Object} linked(): id of the last recording linked, 0 for none.
 */
const run = (cmid, body, submit, searching) => {
    const session = body.querySelector('#googlemeet-link-session');
    const query = body.querySelector('#googlemeet-link-query');
    const region = name => body.querySelector('[data-region="googlemeet-link-' + name + '"]');
    const videos = region('videos');
    let linked = 0;
    let asked = 0;
    let timer = null;

    const chosen = () => videos.querySelector('input[name="googlemeet-link-video"]:checked');

    /**
     * Search with what the two fields say now. Only the answer to the last question is shown.
     *
     * @returns {void}
     */
    const search = () => {
        clearTimeout(timer);
        const mine = ++asked;
        submit.disabled = true;
        videos.replaceChildren();
        showBox(region('error'), '', '');
        announce(region('status'), searching);
        Ajax.call([{
            methodname: 'mod_googlemeet_search_drive_videos',
            args: {
                coursemoduleid: cmid,
                sessionid: session.value,
                query: query.value.trim(),
            },
        }])[0].then(found => Promise.all([
            found,
            Templates.renderForPromise('mod_googlemeet/link_recording_videos', found),
        ])).then(([found, {html, js}]) => {
            if (mine === asked) {
                Templates.replaceNodeContents(videos, html, js);
                announce(region('status'), found.message);
            }
            return;
        }).catch(error => {
            if (mine === asked) {
                announce(region('status'), '');
                showBox(region('error'), error.message, 'alert-danger');
            }
        });
    };

    /**
     * Link the chosen video, and show the list again with what changed.
     *
     * @returns {void}
     */
    const link = () => {
        const video = chosen();
        if (!video) {
            return;
        }
        const option = session.selectedOptions[0];
        submit.disabled = true;
        showBox(region('error'), '', '');
        showBox(region('done'), '', '');
        Ajax.call([{
            methodname: 'mod_googlemeet_link_recording',
            args: {
                coursemoduleid: cmid,
                driveid: video.value,
                sessionid: session.value,
            },
        }])[0].then(response => {
            linked = response.recordingid;
            if (option.dataset.label) {
                // It has a recording now.
                option.textContent = option.dataset.label;
            }
            showBox(region('done'), response.message, 'alert-success');
            // The button that had the focus is off until another video is chosen.
            focusOn(region('done'));
            search();
            return response;
        }).catch(error => {
            submit.disabled = !chosen();
            showBox(region('error'), error.message, 'alert-danger');
        });
    };

    session.addEventListener('change', search);
    query.addEventListener('input', () => {
        const pending = new Pending('mod_googlemeet/link_recording:search');
        clearTimeout(timer);
        timer = setTimeout(search, SEARCH_DEBOUNCE_MS);
        setTimeout(() => pending.resolve(), SEARCH_DEBOUNCE_MS);
    });
    query.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.isComposing) {
            event.preventDefault();
            search();
        }
    });
    videos.addEventListener('change', () => {
        submit.disabled = !chosen();
    });
    submit.addEventListener('click', link);
    search();

    return {linked: () => linked};
};

/**
 * Open the dialogue.
 *
 * @param {number} cmid Course module id.
 * @param {HTMLElement} trigger The button pressed.
 * @returns {Promise}
 */
const open = async(cmid, trigger) => {
    const [title, submitlabel, closelabel, searching] = await getStrings([
        {key: 'linkrecording', component: 'mod_googlemeet'},
        {key: 'linkrecording_submit', component: 'mod_googlemeet'},
        {key: 'closebuttontitle', component: 'core'},
        {key: 'linkrecording_searching', component: 'mod_googlemeet'},
    ]);
    const modal = await Modal.create({
        title,
        body: document.querySelector('[data-region="googlemeet-link-dialogue"]').innerHTML,
        footer: '<button type="button" class="btn btn-secondary" data-action="hide"></button>' +
            '<button type="button" class="btn btn-primary" data-action="googlemeet-link-submit" disabled></button>',
        large: true,
        removeOnClose: true,
        returnElement: trigger,
    });
    const root = modal.getRoot()[0];
    root.querySelector('.modal-footer [data-action="hide"]').textContent = closelabel;
    const submit = root.querySelector('[data-action="googlemeet-link-submit"]');
    submit.textContent = submitlabel;
    await modal.show();
    const dialogue = run(cmid, root.querySelector('[data-region="googlemeet-link-body"]'), submit, searching);
    modal.getRoot().on(ModalEvents.hidden, () => {
        if (dialogue.linked()) {
            reloadWithFocus(['#googlemeet-row-actions-' + dialogue.linked(), LIST_TITLE]);
        }
    });
};

/**
 * Wire the button of the sync panel.
 *
 * @param {number} cmid Course module id.
 * @returns {void}
 */
export const init = cmid => {
    document.querySelectorAll('[data-action="googlemeet-link-recording"]').forEach(button => {
        button.addEventListener('click', () => {
            open(cmid, button).catch(Notification.exception);
        });
    });
};
