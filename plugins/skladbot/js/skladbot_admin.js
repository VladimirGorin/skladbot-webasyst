$(document).ready(function() {
    // Перехватываем клик по кнопке "Сохранить" на странице товара
    $(document).on('click', '.js-product-save', function() {
        // Ждем 1 секунду, чтобы Webasyst успел сохранить товар в базу
        setTimeout(function() {
            // Берем ID товара из URL (например, /products/17/sku/)
            var url = window.location.pathname;
            var matches = url.match(/products\/(\d+)/);

            if (matches && matches[1]) {
                var productId = matches[1];

                // Отправляем запрос нашему контроллеру syncAll, передавая ID
                $.post('?plugin=skladbot&module=backend&action=syncAll', { product_id: productId }, function(r) {
                    if (r.status === 'ok') {
                        console.log('Skladbot: Товар ' + productId + ' отправлен на склад.');
                    } else {
                        console.error('Skladbot: Ошибка синхронизации', r);
                    }
                }, 'json');
            }
        }, 1000);
    });
});
