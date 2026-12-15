(() => {
    const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
    const { getSetting } = window.wc.wcSettings;
    const { createElement } = window.wp.element;
    const { decodeEntities } = window.wp.htmlEntities;

    const settings = getSetting('pos_router_data', {});
    const title = decodeEntities(settings.title || 'Banka veya kredi kartı');
    const content = createElement('div', null, decodeEntities(settings.description || ''));

    registerPaymentMethod({
        name: 'pos_router',
        label: createElement('span', null, title),
        ariaLabel: title,
        content,
        edit: content,
        canMakePayment: () => true,
        supports: { features: settings.supports || ['products'] },
    });
})();
