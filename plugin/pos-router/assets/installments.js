/** Seçenekli üründe, seçilen seçeneğin taksit tablosunu gösterir. WooCommerce olayları jQuery ile gelir. */
jQuery(($) => {
    const box = document.querySelector('[data-pos-router-plans]');

    $('.variations_form')
        .on('found_variation', (event, variation) => {
            // HTML, mağazanın kendi şablonundan kaçışlanmış olarak gelir.
            box.innerHTML = variation.pos_router_plans || '';
        })
        .on('reset_data', () => {
            box.replaceChildren();
        });
});
