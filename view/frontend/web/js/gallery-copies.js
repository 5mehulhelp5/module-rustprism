/**
 * Gives the product gallery the copies of its pictures.
 *
 * The page marks the URL of a gallery picture that has a copy: `…/a.jpg#rp=aw,31` says there is an
 * AVIF (`a`) and a WebP (`w`) copy, and that the media directory ends after 31 characters. This mixin
 * takes the marks off before the gallery sees its data, and names the copy in their place when the
 * browser can show it: `…/optimized/…/a.jpg.avif`. Which format the browser takes is read from a
 * hidden picture element the page carries next to the data: the browser itself has chosen one of its
 * sources. With no such element, or a browser that takes neither format, the originals are named.
 *
 * The same is done with the pictures the gallery is handed later (an option that changes them).
 */
define([], function () {
    'use strict';

    var MARK = /#rp=([aw]{1,2}),(\d+)$/,
        KEYS = ['thumb', 'img', 'full'],
        COPY_FOLDER = 'optimized/',
        taken;

    /**
     * The formats the browser takes: 'aw' for AVIF and WebP, 'w' for WebP only, '' for neither.
     *
     * @returns {String}
     */
    function formats() {
        var probe, chosen;

        if (!taken) {
            probe = document.querySelector('picture[data-rustprism-probe] > img');
            chosen = probe && probe.currentSrc || '';
            taken = chosen.indexOf('data:image/avif') === 0 ? 'aw' : chosen.indexOf('data:image/webp') === 0 ? 'w' : '';
        }

        return taken;
    }

    /**
     * A URL without its mark: the copy the browser can show, or the original.
     *
     * @param {*} url
     * @returns {*}
     */
    function copy(url) {
        var found = typeof url === 'string' ? MARK.exec(url) : null,
            plain, at, format;

        if (!found) {
            return url;
        }
        plain = url.slice(0, found.index);
        at = parseInt(found[2], 10);
        format = formats().indexOf('a') >= 0 && found[1].indexOf('a') >= 0 ? 'avif' :
            formats().indexOf('w') >= 0 && found[1].indexOf('w') >= 0 ? 'webp' : '';

        if (format === '' || at < 1 || at > plain.length) {
            return plain;
        }

        return plain.slice(0, at) + COPY_FOLDER + plain.slice(at) + '.' + format;
    }

    /**
     * A gallery item with its pictures named as the browser can show them.
     *
     * @param {*} item
     * @returns {*}
     */
    function named(item) {
        var result, key, i;

        if (!item || typeof item !== 'object') {
            return item;
        }
        result = {};

        for (key in item) {
            if (Object.prototype.hasOwnProperty.call(item, key)) {
                result[key] = item[key];
            }
        }

        for (i = 0; i < KEYS.length; i++) {
            if (Object.prototype.hasOwnProperty.call(result, KEYS[i])) {
                result[KEYS[i]] = copy(result[KEYS[i]]);
            }
        }

        return result;
    }

    /**
     * A list of gallery items, each named.
     *
     * @param {*} items
     * @returns {*}
     */
    function namedAll(items) {
        return Array.isArray(items) ? items.map(named) : items;
    }

    return function (Gallery) {
        return Gallery.extend({
            /**
             * @param {Object} config
             * @param {String} element
             */
            initialize: function (config, element) {
                var api, updateData, updateDataByIndex;

                if (config && Array.isArray(config.data)) {
                    config.data = namedAll(config.data);
                }
                this._super(config, element);
                api = this.settings && this.settings.api;

                if (api && typeof api.updateData === 'function') {
                    updateData = api.updateData;
                    api.updateData = function (data) {
                        return updateData.call(this, namedAll(data));
                    };
                }

                if (api && typeof api.updateDataByIndex === 'function') {
                    updateDataByIndex = api.updateDataByIndex;
                    api.updateDataByIndex = function (index, item) {
                        return updateDataByIndex.call(this, index, named(item));
                    };
                }

                return this;
            }
        });
    };
});
