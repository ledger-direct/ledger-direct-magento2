/**
 * Opens the order view's tab "LedgerDirect" when the page was asked for it (`active_tab`), as after
 * "Refresh".
 *
 * Magento hands its tabs widget the tab to open as the id that the tab's link shares with the link's
 * list item. The widget looks that id up, finds the list item instead of the link and opens the
 * first tab. This opens the tab through the widget: at once when the widget exists already,
 * otherwise as soon as it is created.
 */
define([
    'jquery'
], function ($) {
    'use strict';

    /**
     * Activates the tab whose link has the given id; nothing when the widget has no such tab
     *
     * @param {Object} widget - the tabs widget (mage/backend/tabs)
     * @param {String} link - the id of the tab's link
     */
    function open(widget, link) {
        var index = widget.anchors.index(widget.anchors.filter(function (position, anchor) {
            return anchor.id === link;
        }));

        if (index >= 0) {
            widget.option('active', index);
        }
    }

    /**
     * @param {Object} config
     * @param {String} config.tabs - the id of the tabs widget's element
     * @param {String} config.link - the id of the tab's link
     */
    return function (config) {
        var tabs = $(document.getElementById(config.tabs)),
            widget = tabs.data('mageTabs');

        if (widget) {
            open(widget, config.link);

            return;
        }

        tabs.on('tabscreate.ledgerDirect', function (event) {
            if (event.target === tabs[0]) {
                tabs.off('tabscreate.ledgerDirect');
                open(tabs.data('mageTabs'), config.link);
            }
        });
    };
});
