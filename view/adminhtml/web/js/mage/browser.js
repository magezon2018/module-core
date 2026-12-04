define([
 	"jquery",
 	"Magento_Ui/js/modal/prompt",
 	"Magento_Ui/js/modal/confirm",
 	"Magento_Ui/js/modal/alert",
 	"Magento_Ui/js/modal/modal",
 	"jquery/jstree/jquery.jstree",
 	"mage/mage",
 	"mage/adminhtml/browser"
], function($, prompt, confirm, alert) {

	window.MgzMediabrowserUtility = {
		windowId: 'modal_dialog_message',

		/**
		 * The z-index the whole Magento modal realm must take so that a Magezon
		 * media-browser dialog paints ABOVE whatever the Mage editor currently
		 * has open. `0` means "no editor on this page" — leave Magento's own
		 * stacking completely alone.
		 *
		 * The number is DERIVED from the editor's own ladder
		 * (`window.mgz.layerManager`), never transcribed here: the floor, the
		 * ceiling and the live layer stack all come from there, so this file
		 * cannot drift away from `ReactAPP/.claude/rules/z-index-layering.md`.
		 *
		 * It is the same rule `@magezon/layer-manager` applies to a NEW layer —
		 * one above the highest open layer, floored at the modal rung and
		 * clamped to that rung's ceiling — so a toast (3000) and a tooltip
		 * (3100) still paint above the dialog, which is what those rungs exist
		 * for. Flooring at the modal rung (rather than only stepping above what
		 * is open) is what also clears the panel band: a dialog opened from a
		 * draggable app-modal window at 1000-1499 has to cover it too.
		 */
		editorLayerZIndex: function() {
			var mgz = window.mgz,
				layerManager = mgz && mgz.layerManager,
				data = mgz && mgz.data,
				selector, layers, highest;

			if (!layerManager || !data) {
				return 0;
			}

			selector = data.select(layerManager.STORE_NAME);

			if (!selector || typeof selector.getLayers !== 'function') {
				return 0;
			}

			layers = selector.getLayers() || {};

			highest = Object.keys(layers).reduce(function(max, id) {
				return Math.max(max, layers[id].zIndex || 0);
			}, 0);

			return Math.min(
				Math.max(layerManager.DEFAULT_Z_INDEX, highest + 1),
				layerManager.MODAL_CEILING
			);
		},

		/**
		 * Lift the Magento modal realm above the editor's layer stack.
		 *
		 * The number goes on `.modals-wrapper`, NOT on the dialog itself:
		 * `position` + `z-index` make that wrapper a STACKING CONTEXT, so every
		 * Magento modal inside it keeps its own 900 / 1001 / 1002 ordering
		 * unchanged — including one opened FROM the media browser, such as
		 * Adobe Stock. Raising only the dialog would have left those nested
		 * modals painting underneath the dialog that opened them.
		 *
		 * The wrapper is a zero-height `static` container of `position: fixed`
		 * children, so `position: relative` moves nothing (measured), and fixed
		 * children stay viewport-positioned — only a transform / filter /
		 * perspective on an ancestor would change that.
		 */
		raiseAboveEditorLayers: function() {
			var zIndex = this.editorLayerZIndex();

			if (!zIndex) {
				return;
			}

			$('.modals-wrapper').css({ position: 'relative', zIndex: zIndex });
		},

		/**
		 * Hand the modal realm back to Magento's own stacking once the dialog
		 * closes. Bound to `modalclosed` once, when the dialog is created.
		 */
		resetStacking: function() {
			$('.modals-wrapper').css({ position: '', zIndex: '' });
		},

		openDialog: function(url, width, height, title, options) {
			var windowId = this.windowId,
			self = this;

			if (options && options.targetElementId) {
				this.targetElementId = options.targetElementId;
				if (window.MediabrowserUtility) {
					window.MediabrowserUtility.targetElementId = options.targetElementId;
				}
			}

			var isNewGallery = url.indexOf('media_gallery') !== -1;

			if (isNewGallery && this.modal && this.modal.length > 0 && this.modal.html().length > 0) {
				this.modal.modal('openModal');
                this.raiseAboveEditorLayers();
                $(document).trigger('contentUpdated');
                return;
            }

            if (!this.modal || this.modal.length === 0) {
                var content = '<div class="popup-window magento-message" id="' + windowId + '"></div>';
                this.modal = $(content).modal($.extend({
                    title: title || 'Insert File...',
                    modalClass: 'magento magento-media-browser',
                    type: 'slide',
                    buttons: []
                }, options));

                // Bound once: the dialog is a singleton, reopened rather than
                // rebuilt, so a per-open binding would stack duplicates.
                this.modal.on('modalclosed', $.proxy(this.resetStacking, this));
            }

            require(['mage/adminhtml/browser'], function(nativeBrowser) {
                nativeBrowser.modal = self.modal;
            });

            this.modal.modal('openModal');
            this.raiseAboveEditorLayers();

            $.ajax({
                url: url,
                type: 'get',
                context: this.modal,
                showLoader: true
            }).done(function(data) {
                self.modal.html(data).trigger('contentUpdated');
            });
		},
		/**
		 * Close the dialog — and do nothing when it is already closed.
		 *
		 * Magento guards `openModal` on `options.isOpen` but NOT `closeModal`,
		 * so a second close re-enters `_close` → `_destroyOverlay`, where
		 * `this.overlay.remove()` runs on the overlay the first close already
		 * set to null: `TypeError: Cannot read properties of null (reading
		 * 'remove')`.
		 *
		 * That is ordinary use, not a corner case. Inserting an image closes
		 * the dialog inside `mgzmediabrowser.insert` and THEN dispatches
		 * `input:update`, whose listener in
		 * `Magezon_Editor/js/gallery-source-picker` closes it again — measured
		 * on editor-smoke as 2 calls and 1 exception on every single pick.
		 *
		 * Guarded HERE rather than by deleting one of those two calls, because
		 * this is the chokepoint they all share — look-book, product-labels,
		 * ui-builder, the RTE and the gen1 builder call it too — and each of
		 * them is entitled to say "make sure this is closed" without knowing
		 * who else already did.
		 *
		 * ⚠ The state does NOT live on `this.modal`. That is the inner
		 * `#modal_dialog_message` element; `_show` sits on the `.modal-slide`
		 * WRAPPER the widget builds around it, so `this.modal.hasClass('_show')`
		 * is always false and a guard written that way turns `closeDialog` into
		 * a permanent no-op (measured before writing this one). `isOpen` on the
		 * widget instance is the value `openModal` itself guards on.
		 *
		 * Unknown state still closes: a guard that cannot read the state must
		 * never be the reason the dialog stays open.
		 */
		closeDialog: function() {
			var widget;

			if (!this.modal) {
				return;
			}

			widget = this.modal.data('mageModal');

			if (widget && widget.options && widget.options.isOpen === false) {
				return;
			}

			this.modal.modal('closeModal');
		}
	};

	$.widget("mage.mgzmediabrowser", $.mage.mediabrowser, {
		eventPrefix: "mgzmediabrowser",
		insert: function(event) {
			var fileRow = $(event.currentTarget);

			if (!fileRow.prop('id')) {
				return false;
			}
			var targetEl = this.getTargetElement();

			if (!targetEl.length) {
				MgzMediabrowserUtility.closeDialog();
				throw "Target element not found for content update";
			}
			return $.ajax({
				url: this.options.onInsertUrl,
				data: {
					filename: fileRow.attr('id'),
					node: this.activeNode.id,
					store: this.options.storeId,
					as_is: targetEl.is('textarea') ? 1 : 0,
					form_key: FORM_KEY
				},
				context: this,
				showLoader: true
			}).done($.proxy(function(data) {

				if (targetEl.is('textarea')) {
					this.insertAtCursor(targetEl.get(0), data);
				} else {
					targetEl.val(data);
				}
				MgzMediabrowserUtility.closeDialog();
				targetEl.focus();
				jQuery(targetEl).change();

				const evt = new CustomEvent("input:update", { detail: data });
				targetEl[0].dispatchEvent?.(evt);
			}, this));
		},

		/**
		 * Find document target element in next order:
		 *  in acive file browser opener:
		 *  - input field with ID: "src" in opener window
		 *  - input field with ID: "href" in opener window
		 *  in document:
		 *  - element with target ID
		 *
		 * return {HTMLElement|null}
		 */
		getTargetElement: function () {
			var opener, targetElementId;
			if (typeof wysiwyg != 'undefined' && wysiwyg.get(this.options.targetElementId)) {
				opener = this.getMediaBrowserOpener() || window;
				targetElementId = tinyMceEditors.get(this.options.targetElementId).getMediaBrowserTargetElementId();
				return $(opener.document.getElementById(targetElementId));
			}
			return $('#' + this.options.targetElementId);
		}

	});

	return $.mage.mgzmediabrowser;
});
