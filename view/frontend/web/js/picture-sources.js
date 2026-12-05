/**
 * Hands a picture element made by this module back to its image.
 *
 * A page offers a copy of a picture as `<picture data-rustprism><source …><img …></picture>`. While
 * the sources are there, the browser shows a source and not what the image's own `src` and `srcset`
 * say. So when other code changes `src` or `srcset` of such an image (an option picker that swaps
 * the product picture, a gallery, a lazy loader), the sources are removed and the image shows what that
 * code set. The same is done when a copy cannot be loaded: the original is shown.
 *
 * One observer on the document, for attribute changes of `src` and `srcset` only; pictures added to the
 * page later are covered without anything being set up for them. No library is needed.
 */
(function () {
    'use strict';

    var MARKER = 'data-rustprism';

    /**
     * The picture element of this module that an element is the image of, or null.
     *
     * @param {Node} node
     * @returns {Element|null}
     */
    function pictureOf(node) {
        var parent = node && node.nodeName === 'IMG' ? node.parentNode : null;

        return parent && parent.nodeName === 'PICTURE' && parent.hasAttribute(MARKER) ? parent : null;
    }

    /**
     * Removes the sources of a picture; true when there were any.
     *
     * @param {Element} picture
     * @returns {boolean}
     */
    function removeSources(picture) {
        var sources = picture.querySelectorAll('source'),
            i;

        for (i = 0; i < sources.length; i++) {
            sources[i].parentNode.removeChild(sources[i]);
        }

        return sources.length > 0;
    }

    /**
     * Shows the original of every picture whose copy has already failed to load.
     */
    function showOriginalsOfBrokenCopies() {
        var images = document.querySelectorAll('picture[' + MARKER + '] > img'),
            i;

        for (i = 0; i < images.length; i++) {
            if (images[i].complete && images[i].naturalWidth === 0) {
                removeSources(images[i].parentNode);
            }
        }
    }

    if (typeof window.MutationObserver === 'function') {
        new window.MutationObserver(function (records) {
            var i, picture;

            for (i = 0; i < records.length; i++) {
                picture = pictureOf(records[i].target);

                if (picture && records[i].target.getAttribute(records[i].attributeName) !== records[i].oldValue) {
                    removeSources(picture);
                }
            }
        }).observe(document.documentElement, {
            subtree: true,
            attributes: true,
            attributeFilter: ['src', 'srcset'],
            attributeOldValue: true
        });
    }

    // error events of images do not bubble; they are seen on their way down
    document.addEventListener('error', function (event) {
        var picture = pictureOf(event.target);

        if (picture) {
            removeSources(picture);
        }
    }, true);

    showOriginalsOfBrokenCopies();
    window.addEventListener('load', showOriginalsOfBrokenCopies);
}());
