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
 * What the module's scripts share: where the focus goes after a reload, live messages and reduced motion.
 *
 * An action that redraws the page would leave a keyboard or screen reader user at its top, with the control
 * they pressed gone. The page they come back to is told here which element continues their work.
 *
 * @module     mod_googlemeet/ui
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Pending from 'core/pending';

/** @var {string} Session storage key of the element that takes the focus after a reload. */
const FOCUS_KEY = 'mod_googlemeet_focus';

/** @var {number} Wait for the page to lay out, and for the recording page to restore its tab and scroll (ms). */
const FOCUS_DELAY_MS = 120;

/**
 * Whether the reader asked for less motion.
 *
 * @returns {boolean}
 */
export const prefersReducedMotion = () =>
    !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);

/**
 * Put a message in a status region, once: the same text again is not a new message.
 *
 * @param {HTMLElement|null} region Element with role="status", already on the page.
 * @param {string} message Plain text.
 * @returns {void}
 */
export const announce = (region, message) => {
    if (region && region.textContent !== message) {
        region.textContent = message;
    }
};

/**
 * Focus an element, also one that takes no focus by itself (a heading) or is inside a closed list.
 *
 * @param {HTMLElement} element Element.
 * @param {boolean} [scroll=true] Bring it to the middle of the window; false leaves the page where it is.
 * @returns {void}
 */
export const focusOn = (element, scroll = true) => {
    for (let details = element.parentElement; details; details = details.parentElement) {
        // The summary of a closed list is visible; anything else in it is not.
        if (details.matches('details') && !(element.matches('summary') && element.parentElement === details)) {
            details.open = true;
        }
    }
    if (element.tabIndex < 0 && !element.hasAttribute('tabindex')) {
        element.setAttribute('tabindex', '-1');
    }
    element.focus({preventScroll: true});
    if (scroll) {
        element.scrollIntoView({block: 'center'});
    }
};

/**
 * Reload the page and give the focus to the first of some elements that exists then.
 *
 * @param {string[]} selectors CSS selectors, the best one first; the last should always be on the page.
 * @param {boolean} [scroll=true] Scroll to it as well.
 * @returns {void}
 */
export const reloadWithFocus = (selectors, scroll = true) => {
    try {
        sessionStorage.setItem(FOCUS_KEY, JSON.stringify({page: window.location.pathname, selectors, scroll}));
    } catch {
        // Storage may be blocked: the action still works, only the focus starts at the top.
    }
    window.location.reload();
};

/**
 * Give the focus to what the action before the reload asked for. Call it once, when the page starts.
 *
 * @returns {void}
 */
export const restoreFocus = () => {
    let wanted = null;
    try {
        wanted = JSON.parse(sessionStorage.getItem(FOCUS_KEY) || 'null');
        sessionStorage.removeItem(FOCUS_KEY);
    } catch {
        return;
    }
    if (!wanted || wanted.page !== window.location.pathname || !Array.isArray(wanted.selectors)) {
        return;
    }
    const pending = new Pending('mod_googlemeet/ui:restoreFocus');
    window.setTimeout(() => {
        const element = wanted.selectors.map(selector => document.querySelector(selector)).find(found => found);
        if (element) {
            focusOn(element, wanted.scroll);
        }
        pending.resolve();
    }, FOCUS_DELAY_MS);
};
