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
        let hasPickUpInShop = $(deliveryMethodSelectClass + ' option').filter(function () {
            return $.trim($(this).text()) === targetText;
        }).length > 0;
        // 「店頭受け取り」が無い場合は、店頭受け取り機能を使わない
        if (!hasPickUpInShop) {
            return;
        } else {
            deliveryInfoEle.addClass('sosc-pickup-layout');
            // ============================
            // 店頭受け取り機能実行
            // ============================
            // 使用要素
            let deliveryMethodSelectEle = $(deliveryMethodSelectClass);     // 配送方法要素
            const deliveryDateSelector = '#delivery_date_select';
            const deliveryTimeSelector = '#delivery_time_select';
            const dateFields = deliveryDateSelector + ', ' + deliveryTimeSelector;
            deliveryMethodSelectEle.closest('tr').children('th').first().text('受け取り方法');
            // 配送先の選択欄と住所欄を、支払い方法の表の後へまとめて移動する。
            const deliveryTable = $('#delivery_table');
            const destinationTable = deliveryTable.prev('table.customer_form');
            const customerAddress = deliveryInfoEle.find('#delivery_flag1:enabled');
            const alternateAddress = deliveryInfoEle.find('#delivery_flag2:enabled');
            let restoreAlternateAddress = null;
            let removedNoPreference = null;
            const paymentInput = $('input[name="offer[payment_name]"]').first();
            const paymentBlock = paymentInput.closest('table').length ? paymentInput.closest('table') : paymentInput.closest('dl');
            if (destinationTable.length && deliveryTable.length && paymentBlock.length &&
                paymentBlock[0] !== destinationTable[0] && paymentBlock[0] !== deliveryTable[0]) {
                paymentBlock.after(destinationTable, deliveryTable);
            }
            // =================================================
            // 配送方法変更イベント(到着希望日がjsで変更が走ったら)
            // =================================================
            $(document).on('change', deliveryMethodSelectClass, function () {
                syncDeliveryDateOptions();
            });
            // 候補だけの更新と、選択欄自体の差し替えを検知する。
            const observer = new MutationObserver(function (records) {
                const dateFieldsChanged = records.some(function (record) {
                    if (record.target.nodeType === 1 && record.target.closest(dateFields)) {
                        return true;
                    }
                    return [...record.addedNodes, ...record.removedNodes].some(node =>
                        node.nodeType === 1 && (node.matches(dateFields) || node.querySelector(dateFields))
                    );
                });
                if (dateFieldsChanged) {
                    syncDateFields(isPickupSelected());
                }
            });
            observer.observe(deliveryInfoEle[0], {childList: true, subtree: true});
            // =================================================
            // 配送方法変更処理
            // =================================================
            function isPickupSelected() {
                return $.trim(deliveryInfoEle.find(deliveryMethodSelectClass + ' option:selected').text()) === targetText;
            }

            function syncDateFields(isStorePickup) {
                const dateField = deliveryInfoEle.find(deliveryDateSelector);
                const dateSelect = dateField[0];
                dateField.closest('tr').children('th').text(isStorePickup ? 'お受け取り希望日' : '到着希望日');
                deliveryInfoEle.find(deliveryTimeSelector).closest('tr').children('th').text(isStorePickup ? 'お受け取り時間' : '到着希望時間');
                if (removedNoPreference && removedNoPreference.next.parentNode !== dateSelect) {
                    // Welcart supplied a new list. Its options take precedence over the old list.
                    removedNoPreference = null;
                }
                if (dateSelect) {
                    const first = dateSelect.options[0];
                    if (isStorePickup && first && $.trim(first.text) === '指定しない') {
                        const next = Array.from(dateSelect.options).slice(1).find(option => !option.disabled && option.value !== '');
                        if (next) {
                            removedNoPreference = {option: first, next: first.nextElementSibling, selected: first.selected};
                            first.remove();
                        }
                    } else if (!isStorePickup && removedNoPreference) {
                        const {option, next, selected} = removedNoPreference;
                        removedNoPreference = null;
                        if (!first || $.trim(first.text) !== '指定しない') {
                            dateSelect.insertBefore(option, next);
                            if (selected) {
                                option.selected = true;
                            }
                        }
                    }
                }
            }

            function syncDeliveryDateOptions() {
                const isStorePickup = isPickupSelected();
                syncDateFields(isStorePickup);
                const payments = $('input[name="offer[payment_name]"]');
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
        }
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

