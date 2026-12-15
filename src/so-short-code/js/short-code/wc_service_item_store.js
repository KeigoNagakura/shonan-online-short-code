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
        const deliveryMethodSelect = $('#delivery_method_select');
        const deliveryOptions = deliveryMethodSelect.find('option:enabled').filter(function () {
            return this.value !== '';
        });
        // 他の配送方法が選べる注文では、Welcartの選択欄をそのまま使う。
        if (deliveryOptions.length !== 1 || $.trim(deliveryOptions.text()) !== 'サービス商品') {
            return;
        }
        // ============================
        // サービス商品機能実行
        // ============================
        // 配送方法をサービス商品に変更
        deliveryMethodSelect
            .val(deliveryOptions.val())
            .trigger('change');
        // 非表示の配送先がWelcartの必須入力にならないよう、購入者情報と同じ配送先に戻す。
        const customerAddress = deliveryInfoEle.find('#delivery_flag1:enabled');
        if (customerAddress.length) {
            if (!customerAddress.is(':checked')) {
                customerAddress.trigger('click');
            }
            customerAddress.closest('table.customer_form').hide();
            deliveryInfoEle.find('#delivery_table').hide();
        }
        // 配送方法非表示
        deliveryMethodSelect.closest('tr').hide();
        // 到着希望日非表示
        $('#delivery_date_select').closest('tr').hide();
        // 到着希望時間非表示
        $('#delivery_time_select').closest('tr').hide();
        // 支払方法の代引きを非表示にする
        const payments = $('input[name="offer[payment_name]"]');
        const codPayments = payments.filter(function () {
            const type = this.getAttribute('data-sosc-payment-type');
            return type === 'cod' || (type === null && $.trim(this.value) === '代引き');
        });
        codPayments.prop('checked', false).each(function () {
            const row = $(this).closest('dt');
            row.hide();
            row.next('dd').hide();
        });

        // 選択済みの有効な支払方法を保持し、必要な場合だけ代替を選ぶ。
        const availablePayments = payments.not(codPayments).filter(function () {
            return !this.disabled && $(this).closest('dt').is(':visible');
        });
        if (!availablePayments.filter(':checked').length) {
            availablePayments.first().trigger('click');
        }
        // Welcartが必須とする注文項目と、サービス商品のLINE名は入力できるようにする。
        const customOrderFieldSelector = 'input[name^="custom_order["], select[name^="custom_order["], textarea[name^="custom_order["]';
        const optionalRows = $(customOrderFieldSelector)
            .closest('tr')
            .filter(function () {
                const row = $(this);
                return !row.children('th').children('em').length &&
                    !row.find('[name="custom_order[service_item_line]"], [name="custom_order[service_item_line][]"], :input[required]').length;
            });
        optionalRows.attr('aria-hidden', 'true').hide();
        optionalRows.find(customOrderFieldSelector).prop('disabled', true);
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
