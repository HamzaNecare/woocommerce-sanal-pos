/**
 * Kart formu. Mağaza sunucusuna yalnızca kartın ilk 8 hanesi (BIN) gider.
 * Tam kart bilgisi, mağazanın açtığı oturumun banka adresine doğrudan gönderilir.
 *
 * Bazı sağlayıcılar (iyzico) kartı kendi sayfasında alır. O zaman isim, tarih ve CVC burada sorulmaz,
 * müşteri yalnızca yönlendirilir ve yazdığı kart numarası hiçbir yere gönderilmez.
 */
(() => {
    const form = document.getElementById('pos-router-form');
    if (!form) {
        return;
    }

    const $ = (id) => document.getElementById(`pos-router-${id}`);
    const fields = { holder: $('holder'), number: $('number'), expiry: $('expiry'), cvv: $('cvv') };
    const errorBox = form.querySelector('[data-error]');
    const installmentsBox = form.querySelector('[data-installments]');
    const optionsBox = form.querySelector('[data-options]');
    const detailsBox = form.querySelector('[data-card-details]');
    const hostedNote = form.querySelector('[data-hosted-note]');
    const button = form.querySelector('button[type="submit"]');
    const payLabel = button.textContent;

    const digits = (value) => value.replace(/\D/g, '');
    const bin = () => digits(fields.number.value).slice(0, 8);
    let loadedBin = '';
    // Sağlayıcının sayfası açılamayıp sıra bankaya geldiyse kartın tamamı yine burada gerekir.
    let cardRequired = false;

    const api = async (path, body) => {
        const response = await fetch(`${form.dataset.api}/${path}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ order: Number(form.dataset.order), key: form.dataset.key, ...body }),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            const error = new Error(data.message || 'Ödeme başlatılamadı. Sayfayı yenileyip yeniden deneyin.');
            error.code = data.code;
            throw error;
        }
        return data;
    };

    const showError = (message, field) => {
        errorBox.textContent = message;
        errorBox.hidden = !message;
        Object.values(fields).forEach((input) => input.removeAttribute('aria-invalid'));
        if (field) {
            field.setAttribute('aria-invalid', 'true');
            field.focus();
        }
    };

    const selected = () => form.querySelector('[name="pos-router-installments"]:checked');
    const hostedBy = () => (cardRequired ? '' : selected()?.dataset.hostedBy ?? '');

    const updateMode = () => {
        const name = hostedBy();
        detailsBox.hidden = Boolean(name);
        hostedNote.textContent = name
            ? `Bu ödeme ${name} üzerinden alınır. Kart üzerindeki ismi, son kullanma tarihini ve güvenlik kodunu ${name} ödeme sayfasında gireceksiniz.`
            : '';
        const total = selected()?.dataset.totalLabel;
        if (name) {
            button.textContent = 'Ödeme sayfasına geç';
        } else {
            button.textContent = total ? `${total} öde` : payLabel;
        }
    };

    const renderInstallments = (options) => {
        optionsBox.replaceChildren(...options.map((option, index) => {
            const input = Object.assign(document.createElement('input'), {
                type: 'radio', name: 'pos-router-installments', value: String(option.count), checked: index === 0,
            });
            input.dataset.hostedBy = option.hosted_by ?? '';
            input.dataset.total = String(option.total);
            input.dataset.totalLabel = option.total_label;
            const text = Object.assign(document.createElement('span'), { textContent: option.label });
            if (option.note) {
                text.append(Object.assign(document.createElement('small'), { textContent: option.note }));
            }
            const row = document.createElement('label');
            row.append(input, text);
            return row;
        }));
        installmentsBox.hidden = options.length === 0;
        updateMode();
    };

    const loadInstallments = async () => {
        const current = bin();
        if (current === loadedBin) {
            return;
        }
        loadedBin = current;
        cardRequired = false;
        renderInstallments([]);
        if (current.length < 8) {
            return;
        }

        try {
            const options = await api('installments', { bin: current });
            // Yanıt gelene kadar kart değiştiyse eski seçenekleri gösterme.
            if (current === bin()) {
                renderInstallments(options);
            }
        } catch (error) {
            loadedBin = '';
            showError(error.message);
        }
    };

    const passesLuhn = (number) => {
        const sum = [...number].reverse().reduce((total, digit, index) => {
            const value = Number(digit) * (index % 2 === 1 ? 2 : 1);
            return total + (value > 9 ? value - 9 : value);
        }, 0);
        return sum % 10 === 0;
    };

    /** Geçerli kart bilgisini döndürür. Hata varsa mesajı gösterip null döndürür. */
    const readCard = () => {
        const number = digits(fields.number.value);
        const expiry = digits(fields.expiry.value);
        const month = Number(expiry.slice(0, 2));
        const year = 2000 + Number(expiry.slice(2));
        const now = new Date();
        const fail = (message, field) => {
            showError(message, field);
            return null;
        };

        if (number.length < 15 || !passesLuhn(number)) {
            return fail('Kart numarasını kontrol edin.', fields.number);
        }
        if (!fields.holder.value.trim()) {
            return fail('Kart üzerindeki ismi yazın.', fields.holder);
        }
        if (expiry.length !== 4 || month < 1 || month > 12) {
            return fail('Son kullanma tarihini AA/YY olarak yazın.', fields.expiry);
        }
        if (year * 12 + month < now.getFullYear() * 12 + now.getMonth() + 1) {
            return fail('Kartın son kullanma tarihi geçmiş.', fields.expiry);
        }
        if (!/^\d{3,4}$/.test(fields.cvv.value)) {
            return fail('Kartın arkasındaki güvenlik kodunu yazın.', fields.cvv);
        }
        return {
            card_number: number,
            exp_month: String(month),
            exp_year: String(year),
            cvv: fields.cvv.value,
            holder: fields.holder.value.trim(),
        };
    };

    const sendToBank = (url, card) => {
        const bankForm = Object.assign(document.createElement('form'), { method: 'post', action: url, hidden: true });
        Object.entries(card).forEach(([name, value]) => {
            bankForm.append(Object.assign(document.createElement('input'), { type: 'hidden', name, value }));
        });
        document.body.append(bankForm);
        bankForm.submit();
    };

    fields.number.addEventListener('input', () => {
        // Önceki denemenin hatası yeni karta aitmiş gibi görünmesin.
        showError('');
        fields.number.value = digits(fields.number.value).slice(0, 19).replace(/(\d{4})(?=\d)/g, '$1 ');
        loadInstallments();
    });
    optionsBox.addEventListener('change', updateMode);
    fields.expiry.addEventListener('input', () => {
        const value = digits(fields.expiry.value).slice(0, 4);
        fields.expiry.value = value.length > 2 ? `${value.slice(0, 2)}/${value.slice(2)}` : value;
    });
    fields.cvv.addEventListener('input', () => {
        fields.cvv.value = digits(fields.cvv.value);
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        showError('');
        const card = hostedBy() ? null : readCard();
        if (!hostedBy() && !card) {
            return;
        }
        const choice = selected();
        if (!choice) {
            showError('Taksit seçenekleri henüz yüklenmedi. Birkaç saniye sonra yeniden deneyin.');
            loadedBin = '';
            loadInstallments();
            return;
        }

        button.disabled = true;
        try {
            const { url, hosted } = await api('session', {
                bin: bin(),
                installments: Number(choice.value),
                total: Number(choice.dataset.total),
            });
            if (hosted) {
                window.location.assign(url);
            } else if (card) {
                sendToBank(url, card);
            } else {
                cardRequired = true;
                button.disabled = false;
                updateMode();
                showError(
                    'Ödeme sayfası açılamadı. Kart bilgilerinizi buraya yazarak devam edebilirsiniz.',
                    passesLuhn(digits(fields.number.value)) ? fields.holder : fields.number,
                );
            }
        } catch (error) {
            button.disabled = false;
            showError(error.message);
            if (error.code === 'pos_router_total_changed') {
                loadedBin = '';
                loadInstallments();
            }
        }
    });

    // Tarayıcının geri tuşuyla dönülürse düğme kilitli kalmasın.
    window.addEventListener('pageshow', () => {
        button.disabled = false;
    });
})();
