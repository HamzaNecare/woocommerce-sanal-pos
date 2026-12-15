<?php

declare(strict_types=1);

namespace MockBank;

/** Bankanın müşteriye gösterdiği sayfalar. */
final readonly class Pages
{
    public function __construct(private Config $config)
    {
    }

    /** @param array<string, mixed> $payment */
    public function smsForm(array $payment, ?string $error = null): string
    {
        $action = $this->e("/pay/{$payment['id']}/3ds");
        $errorHtml = $error === null ? '' : '<p class="error" role="alert">' . $this->e($error) . '</p>';
        $installments = (int) $payment['installments'] === 1 ? 'Tek çekim' : $payment['installments'] . ' taksit';

        return $this->layout('3D Secure doğrulama', <<<HTML
            <h1>Ödemeyi onaylayın</h1>
            <dl>
                <div><dt>Sipariş</dt><dd>#{$this->e($payment['order_id'])}</dd></div>
                <div><dt>Tutar</dt><dd>{$this->e($this->amount($payment))}</dd></div>
                <div><dt>Taksit</dt><dd>{$this->e($installments)}</dd></div>
                <div><dt>Kart</dt><dd>{$this->e($payment['masked_card'])}</dd></div>
            </dl>
            {$errorHtml}
            <form method="post" action="{$action}">
                <label for="code">SMS ile gelen 6 haneli kod</label>
                <input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" autofocus>
                <p class="hint">Test ortamı: kod her zaman 123456</p>
                <button name="action" value="confirm">Onayla</button>
                <button name="action" value="cancel" class="secondary">Vazgeç</button>
            </form>
            HTML);
    }

    /** @param array<string, string> $fields */
    public function returnToShop(string $url, array $fields): string
    {
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="' . $this->e($name) . '" value="' . $this->e($value) . '">';
        }

        return $this->layout('Mağazaya dönülüyor', <<<HTML
            <h1>Mağazaya dönülüyor</h1>
            <form id="return" method="post" action="{$this->e($url)}">
                {$inputs}
                <button>Mağazaya dön</button>
            </form>
            <script>document.getElementById('return').submit();</script>
            HTML);
    }

    public function message(string $title, string $text): string
    {
        return $this->layout($title, "<h1>{$this->e($title)}</h1><p>{$this->e($text)}</p>");
    }

    private function layout(string $title, string $content): string
    {
        return <<<HTML
            <!doctype html>
            <html lang="tr">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>{$this->e($title)} - {$this->e($this->config->name)}</title>
                <style>
                    * { box-sizing: border-box; }
                    body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 16px;
                           background: #eef1f5; color: #1b2430; font: 16px/1.5 system-ui, sans-serif; }
                    main { width: 100%; max-width: 400px; background: #fff; border-radius: 12px; overflow: hidden;
                           box-shadow: 0 4px 24px rgb(27 36 48 / .12); }
                    header { background: {$this->e($this->config->color)}; color: #fff; padding: 16px 24px;
                             display: flex; justify-content: space-between; align-items: center; font-weight: 600; }
                    header small { border: 1px solid #fff; border-radius: 4px; padding: 1px 8px; font-weight: 500; }
                    section { padding: 24px; }
                    h1 { font-size: 20px; margin: 0 0 16px; }
                    dl { margin: 0 0 20px; }
                    dl div { display: flex; justify-content: space-between; padding: 6px 0; border-bottom: 1px solid #e6eaef; }
                    dt { color: #55616f; } dd { margin: 0; font-variant-numeric: tabular-nums; }
                    label { display: block; font-weight: 600; margin-bottom: 6px; }
                    input { width: 100%; padding: 12px; font-size: 20px; letter-spacing: .3em; text-align: center;
                            border: 1px solid #8895a5; border-radius: 8px; }
                    button { width: 100%; margin-top: 8px; padding: 12px; border: 0; border-radius: 8px; font: inherit;
                             font-weight: 600; background: {$this->e($this->config->color)}; color: #fff; cursor: pointer; }
                    button.secondary { background: none; color: #55616f; }
                    :focus-visible { outline: 3px solid #f0a500; outline-offset: 2px; }
                    .hint { color: #55616f; font-size: 14px; margin: 6px 0 12px; }
                    .error { background: #fdecea; color: #8c1d13; border-radius: 8px; padding: 10px 12px; }
                </style>
            </head>
            <body><main><header>{$this->e($this->config->name)}<small>TEST</small></header><section>{$content}</section></main></body>
            </html>
            HTML;
    }

    /** @param array<string, mixed> $payment */
    private function amount(array $payment): string
    {
        return number_format((int) $payment['amount'] / 100, 2, ',', '.') . ' ' . ($payment['currency'] === 'TRY' ? 'TL' : $payment['currency']);
    }

    private function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
