(function ($) {
/**
 * --------------------------
 * WelCart用
 * サービス商品機能
 * --------------------------
 */
$(function () {
    const deliveryInfoEle = $('#delivery-info');  // 配送・支払い設定
    const infoConfirmEle = $('#info-confirm');    // 内容確認

    if (deliveryInfoEle.length > 0) {
        // ============================
        // 配送・支払い設定画面設定
        // ============================
        const methodSelector = '#delivery_method_select';
        const customFields = 'input[name^="custom_order["], select[name^="custom_order["], textarea[name^="custom_order["]';
        const hiddenRows = new Map();
        const disabledFields = new Set();
        let serviceOnly = false;
        let alternateSelected = false;

        function hideRows(rows) {
            rows.each(function () {
                if (!hiddenRows.has(this)) hiddenRows.set(this, this.style.display);
                this.style.display = 'none';
            });
        }

        function restoreDelivery() {
            serviceOnly = false;
            hiddenRows.forEach((display, row) => { row.style.display = display; });
            hiddenRows.clear();
            disabledFields.forEach(field => { field.disabled = false; });
            disabledFields.clear();
            if (alternateSelected) {
                deliveryInfoEle.find('#delivery_flag2:enabled:not(:checked)').trigger('click');
            }
            deliveryInfoEle.removeClass('sosc-service-only').trigger('sosc:service-ended');
        }

        const paymentSelector = 'input[name="offer[payment_name]"]';
        function syncServicePayments() {
            const payments = deliveryInfoEle.find(paymentSelector);
            const codPayments = payments.filter(function () {
                const type = this.getAttribute('data-sosc-payment-type');
                return type === 'cod' || (type === null && $.trim(this.value) === '代引き');
            });
            codPayments.prop('checked', false).each(function () {
                const row = $(this).closest('dt');
                hideRows(row.add(row.next('dd')));
            });
            // 選択済みの有効な支払方法を保持し、必要な場合だけ代替を選ぶ。
            const availablePayments = payments.not(codPayments).filter(function () {
                return !this.disabled && $(this).closest('dt').is(':visible');
            });
            if (!availablePayments.filter(':checked').length) {
                availablePayments.first().trigger('click');
            }
        }

        function syncService() {
            const method = deliveryInfoEle.find(methodSelector);
            const options = method.find('option:enabled').filter(function () {
                return this.value !== '' && !this.closest('optgroup:disabled');
            });
            if (options.length !== 1 || options.text().trim() !== 'サービス商品') {
                if (serviceOnly) restoreDelivery();
                return;
            }
            if (!serviceOnly || method.val() !== options.val()) {
                const entering = !serviceOnly;
                serviceOnly = true;
                method.val(options.val()).trigger('change');
                if (entering) {
                    alternateSelected = deliveryInfoEle.find('#delivery_flag2:enabled').is(':checked');
                    deliveryInfoEle.addClass('sosc-service-only');
                }
            }
            const customer = deliveryInfoEle.find('#delivery_flag1:enabled');
            if (customer.length) {
                if (!customer.is(':checked')) customer.trigger('click');
                hideRows(customer.closest('table.customer_form').add(deliveryInfoEle.find('#delivery_table')));
            }
            hideRows(method.add(deliveryInfoEle.find('#delivery_date_select, #delivery_time_select')).closest('tr'));
            // 必須項目とLINE名を残し、配送候補が増えたら変更した項目だけを戻す。
            const orderRows = deliveryInfoEle.find(customFields).closest('tr');
            const optional = orderRows.filter(function () {
                const row = $(this);
                return !row.children('th').children('em').length &&
                    !row.find('[name="custom_order[service_item_line]"], [name="custom_order[service_item_line][]"], :input[required]').length;
            });
            // Restore only fields that this module disabled before they became required.
            orderRows.not(optional).each(function () {
                if (hiddenRows.has(this)) {
                    this.style.display = hiddenRows.get(this);
                    hiddenRows.delete(this);
                }
                $(this).find(customFields).each(function () {
                    if (disabledFields.delete(this)) this.disabled = false;
                });
            });
            hideRows(optional);
            optional.find(customFields).filter(':enabled').each(function () {
                disabledFields.add(this);
                this.disabled = true;
            });
            syncServicePayments();
        }

        const fields = [methodSelector, paymentSelector, customFields, '#delivery_date_select', '#delivery_time_select', '#delivery_flag1'].join(', ');
        const observer = new MutationObserver(function (records) {
            if (records.some(record => record.target.closest(methodSelector) ||
                (record.type === 'attributes' && record.target.matches(paymentSelector)) ||
                (record.attributeName === 'required' && record.target.matches(customFields)) ||
                [...record.addedNodes, ...record.removedNodes].some(node =>
                    node.nodeType === 1 && (node.matches(fields) || node.querySelector(fields))
                ))) {
                syncService();
            }
        });
        observer.observe(deliveryInfoEle[0], {childList: true, subtree: true, attributes: true, attributeFilter: ['disabled', 'required']});
        syncService();
    } else if (infoConfirmEle.length > 0) {
        // ============================
        // 内容確認画面設定
        // ============================
        const confirmTable = $('#confirm_table');
        // 配送方法を確認
        const deliveryMethod = confirmTable.find('th').filter(function () {
            return ['配送方法', '受け取り方法'].includes($(this).text().trim());
        }).next('td').text().trim();
        if (deliveryMethod === 'サービス商品') {
            // 到着希望日を非表示
            confirmTable.find('th').filter(function () {
                return $(this).text().trim() === '到着希望日';
            }).closest('tr').hide();
            // 到着希望時間を非表示
            confirmTable.find('th').filter(function () {
                return $(this).text().trim() === '到着希望時間';
            }).closest('tr').hide();
            // 配送先情報を非表示
            confirmTable.find('h3').filter(function () {
                return $(this).text().trim() === '配送先情報';
            }).closest('tr').nextUntil('tr:has(h3)').hide().end().hide();
        }
    }
});
})(jQuery);
