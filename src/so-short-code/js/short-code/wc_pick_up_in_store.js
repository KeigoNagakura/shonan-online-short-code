(function ($) {
/**
 * --------------------------
 * WelCart用
 * 店頭受け取り機能
 * --------------------------
 */
$(function () {
    let deliveryInfoEle = $('#delivery-info');  // 配送・支払い設定
    let infoConfirmEle = $('#info-confirm');    // 内容確認
    if (deliveryInfoEle.length > 0) {
        // ============================
        // 配送・支払い設定画面設定
        // ============================
        // 使用要素
        let deliveryMethodSelectClass = '#delivery_method_select';      // 配送方法クラス
        let targetText = '店頭受け取り';
        // ============================
        // 配送方法に「店頭受け取り」が存在するか確認
        // ============================
        const deliveryDateSelector = '#delivery_date_select';
        const deliveryTimeSelector = '#delivery_time_select';
        const dateFields = deliveryDateSelector + ', ' + deliveryTimeSelector;
        // 配送先の選択欄と住所欄を、支払い方法の表の後へまとめて移動する。
        const addressFields = '#delivery_table, #delivery_flag1, #delivery_flag2';
        let restoreAlternateAddress = null;
        let removedNoPreference = null;
        const paymentSelector = 'input[name="offer[payment_name]"]';
        let originalPosition = null;
        function syncLayout(deliveryTable, destinationTable) {
            const method = deliveryInfoEle.find(deliveryMethodSelectClass);
            const available = method.find('option:enabled').toArray().some(option =>
                option.value !== '' && !option.closest('optgroup:disabled') && option.text.trim() === targetText
            );
            const wasAvailable = deliveryInfoEle.hasClass('sosc-pickup-layout');
            if (!available && !wasAvailable) return false;
            deliveryInfoEle.toggleClass('sosc-pickup-layout', available);
            method.closest('tr').children('th').first().text(available ? '受け取り方法' : '配送方法');
            if (available && !originalPosition && destinationTable.length && deliveryTable.length) {
                const input = deliveryInfoEle.find(paymentSelector).first();
                const block = input.closest('table').length ? input.closest('table') : input.closest('dl');
                if (block.length && !block.is(destinationTable) && !block.is(deliveryTable)) {
                    originalPosition = document.createComment('配送先');
                    destinationTable.before(originalPosition);
                    block.after(destinationTable, deliveryTable);
                }
            } else if (!available && originalPosition) {
                if (destinationTable.length && deliveryTable.length) {
                    originalPosition.replaceWith(destinationTable[0], deliveryTable[0]);
                } else {
                    originalPosition.remove();
                }
                originalPosition = null;
            }
            return true;
        }
        deliveryInfoEle.on('sosc:service-ended', syncDeliveryDateOptions);
        // =================================================
        // 配送方法変更イベント(到着希望日がjsで変更が走ったら)
        // =================================================
        $(document).on('change', deliveryMethodSelectClass, function () {
            syncDeliveryDateOptions();
        });
        // 候補だけの更新と、選択欄自体の差し替えを検知する。
        function fieldsChanged(records, selector) {
            return records.some(function (record) {
                if (record.target.nodeType === 1 && record.target.closest(selector)) {
                    return true;
                }
                return [...record.addedNodes, ...record.removedNodes].some(node =>
                    node.nodeType === 1 && (node.matches(selector) || node.querySelector(selector))
                );
            });
        }
        const observer = new MutationObserver(function (records) {
            if (fieldsChanged(records, [deliveryMethodSelectClass, paymentSelector, addressFields].join(', '))) {
                // Welcart can replace controls without firing a change event.
                syncDeliveryDateOptions();
            } else if (deliveryInfoEle.hasClass('sosc-pickup-layout') && fieldsChanged(records, dateFields)) {
                syncDateFields(isPickupSelected());
            }
        });
        observer.observe(deliveryInfoEle[0], {childList: true, subtree: true, attributes: true, attributeFilter: ['disabled']});
        // =================================================
        // 配送方法変更処理
        // =================================================
        function isPickupSelected() {
            const option = deliveryInfoEle.find(deliveryMethodSelectClass + ' option:selected:enabled')[0];
            return !!option && option.value !== '' && !option.closest('optgroup:disabled') && option.text.trim() === targetText;
        }

        function syncDateFields(isStorePickup) {
            const dateField = deliveryInfoEle.find(deliveryDateSelector);
            const dateSelect = dateField[0];
            dateField.closest('tr').children('th').text(isStorePickup ? 'お受け取り希望日' : '到着希望日');
            deliveryInfoEle.find(deliveryTimeSelector).closest('tr').children('th').text(isStorePickup ? 'お受け取り時間' : '到着希望時間');
            if (removedNoPreference && (!dateSelect || !dateSelect.contains(removedNoPreference.anchor) ||
                !dateSelect.contains(removedNoPreference.candidate))) {
                // Welcart supplied a new list. Its options take precedence over the old list.
                removedNoPreference.anchor.remove();
                removedNoPreference = null;
            }
            if (dateSelect) {
                const first = dateSelect.options[0];
                if (isStorePickup && first && $.trim(first.text) === '指定しない') {
                    const candidate = Array.from(dateSelect.options).slice(1).find(option =>
                        !option.disabled && !option.closest('optgroup:disabled') && option.value !== ''
                    );
                    if (candidate) {
                        const anchor = document.createComment('指定しない');
                        removedNoPreference = {option: first, anchor, candidate, selected: first.selected};
                        first.replaceWith(anchor);
                        if (removedNoPreference.selected) candidate.selected = true;
                    }
                } else if (!isStorePickup && removedNoPreference) {
                    const {option, anchor, selected} = removedNoPreference;
                    removedNoPreference = null;
                    if (!first || $.trim(first.text) !== '指定しない') {
                        anchor.replaceWith(option);
                        if (selected) {
                            option.selected = true;
                        }
                    } else {
                        anchor.remove();
                    }
                }
            }
        }

        function syncDeliveryDateOptions() {
            if (deliveryInfoEle.hasClass('sosc-service-only')) return;
            // Welcart can replace the entire address section between selections.
            const deliveryTable = deliveryInfoEle.find('#delivery_table');
            const destinationTable = deliveryTable.prev('table.customer_form');
            if (!syncLayout(deliveryTable, destinationTable)) return;
            const customerAddress = deliveryInfoEle.find('#delivery_flag1:enabled');
            const alternateAddress = deliveryInfoEle.find('#delivery_flag2:enabled');
            const isStorePickup = isPickupSelected();
            syncDateFields(isStorePickup);
            const payments = deliveryInfoEle.find(paymentSelector);
            const codPayments = payments.filter(function () {
                const type = this.getAttribute('data-sosc-payment-type');
                return type === 'cod' || (type === null && $.trim(this.value) === '代引き');
            });
            deliveryInfoEle.toggleClass('sosc-pickup-selected', isStorePickup);
            codPayments.each(function () {
                const row = $(this).closest('dt');
                row.add(row.next('dd')).toggleClass('sosc-pickup-cod-hidden', isStorePickup);
            });
            if (isStorePickup) {
                // 店頭受け取りを選択
                // 配送先テーブルを非表示にする
                if (customerAddress.length) {
                    if (restoreAlternateAddress === null) {
                        restoreAlternateAddress = alternateAddress.is(':checked');
                    }
                    if (!customerAddress.is(':checked')) {
                        customerAddress.trigger('click');
                    }
                    deliveryTable.hide();
                    destinationTable.hide();
                }
                // 支払方法の代引きを非表示にする
                const wasCodSelected = codPayments.is(':checked');
                codPayments.prop('checked', false);
                if (wasCodSelected) {
                    payments.not(codPayments).filter(function () {
                        return !this.disabled && $(this).closest('dt').is(':visible');
                    }).first().trigger('click');
                }
            } else {
                // それ以外を選択
                // 配送先を表示
                if (restoreAlternateAddress !== null) {
                    const restore = restoreAlternateAddress;
                    restoreAlternateAddress = null;
                    destinationTable.show();
                    if (restore) {
                        alternateAddress.trigger('click');
                    }
                    deliveryTable.toggle(alternateAddress.is(':checked'));
                }
            }
        }
        syncDeliveryDateOptions();
    } else if (infoConfirmEle.length > 0) {
        // ============================
        // 内容確認画面設定
        // ============================
        const deliveryMethodHeading = infoConfirmEle.find('#confirm_table th').filter(function () {
            return $(this).text().trim() === '配送方法';
        });
        if (deliveryMethodHeading.next('td').text().trim() === '店頭受け取り') {
            deliveryMethodHeading.text('受け取り方法');
            // 到着希望日カラムの文言変更
            $('#confirm_table th').filter(function () {
                return $(this).text().trim() === '到着希望日';
            }).text('お受け取り希望日');
            // 到着希望時間の文言変更
            $('#confirm_table th').filter(function () {
                return $(this).text().trim() === '到着希望時間';
            }).text('お受け取り時間');
            // 配送先情報の文言変更
            $('#confirm_table h3').filter(function () {
                return $(this).text().trim() === '配送先情報';
            }).closest('tr').nextUntil('tr:has(h3)').hide().end().hide();
        }
    }
});
})(jQuery);

