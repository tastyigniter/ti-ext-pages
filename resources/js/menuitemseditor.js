/*
 * The menu item editor. Provides tools for managing the
 * menu items.
 *
 * Data attributes:
 * - data-control="menu-item-editor" - enables the widget on the menu items connector container
 *
 * JavaScript API:
 * ti.widget.getOrCreate(el, 'menuItemsEditor')
 */
;(function () {
    "use strict";

    class MenuItemsEditor {
        constructor(element, options) {
            this.el = element
            this.options = options
            this.modalElement = null
            this.properties = undefined

            this.onLoadItem = this.onLoadItem.bind(this)
            this.onModalLoaded = this.onModalLoaded.bind(this)
            this.onChangeType = this.onChangeType.bind(this)

            this.init()
        }

        init() {
            this.alias = ti.utils.data(this.el, 'alias')
            this.typeInfo = {}

            ti.on(this.el, 'click', '[data-control="load-item"]', this.onLoadItem)

            window.addEventListener('ti:recordEditor.modalShown', this.onModalLoaded)

            ti.on(document, 'change', 'select[data-toggle="menu-item-type"]', this.onChangeType)
        }

        dispose() {
            ti.off(this.el, 'click', '[data-control="load-item"]', this.onLoadItem)
            window.removeEventListener('ti:recordEditor.modalShown', this.onModalLoaded)
            ti.off(document, 'change', 'select[data-toggle="menu-item-type"]', this.onChangeType)
            ti.widget.forget(this.el, 'menuItemsEditor')

            this.modalElement = null
            this.el = null
            this.options = null
        }

        onChangeType(event, select) {
            const type = select.value

            if (this.typeInfo[type] !== undefined) {
                this.applyTypeInfo(this.typeInfo[type], type)
                return
            }

            const recordIdInput = this.modalElement ? this.modalElement.querySelector('[name="recordId"]') : null

            ti.loadingIndicator.show()
            ti.request(ti.utils.data(select, 'handler'), {
                data: {type: type, recordId: recordIdInput ? recordIdInput.value : undefined},
            }).then((json) => {
                ti.loadingIndicator.hide()
                this.typeInfo[type] = json.menuItemTypeInfo
                this.applyTypeInfo(json.menuItemTypeInfo, type)
            }, () => {
                ti.loadingIndicator.hide()
            })
        }

        applyTypeInfo(typeInfo, type) {
            const modalElement = this.modalElement,
                urlFormGroup = modalElement.querySelectorAll('div[data-field-name="url"]')

            this.applyTypeInfoReferences(typeInfo.references, modalElement)

            ti.utils.toggle(urlFormGroup, type === 'url')

            ti.render.trigger()
        }

        applyTypeInfoReferences(references, modalElement) {
            const reference = modalElement.querySelector('div[data-field-name="reference"]')
            if (!reference) return

            const selector = reference.querySelector('select')
            let selected = selector ? selector.value : ''
            const choices = []

            selected = selected ? selected : (this.properties ? this.properties.reference : undefined)

            if (references) {
                ti.utils.show(reference)

                Object.keys(references).forEach((index) => {
                    choices.push({value: index, label: references[index], selected: selected === index})
                })

                if (selector) ti.widget.getOrCreate(selector, 'selectList').setChoices(choices)
            } else {
                ti.utils.hide(reference)
            }
        }

        onModalLoaded(event) {
            const modalElement = event.detail.element
            this.modalElement = modalElement

            ti.utils.hide(modalElement.querySelectorAll('.form-group-hide'))

            const typeSelect = modalElement.querySelector('select[data-toggle="menu-item-type"]')
            if (typeSelect) typeSelect.dispatchEvent(new Event('change', {bubbles: true}))
        }

        onLoadItem(event, button) {
            const propertiesEl = button.querySelector('[data-properties]')

            this.properties = propertiesEl ? ti.utils.data(propertiesEl, 'properties') : undefined
        }
    }

    MenuItemsEditor.DEFAULTS = {}

    ti.widget('menuItemsEditor', MenuItemsEditor, {
        selector: '[data-control="menu-item-editor"]',
        dataKey: 'ti.menuitemseditor',
    })
})();
