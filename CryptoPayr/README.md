# CryptoPayr for Paymenter

Accept Bitcoin, USDT, Ethereum and 110+ cryptocurrencies on your Paymenter invoices.

## Install

1. In Paymenter, go to **Admin → Extensions** and upload `cryptopayr-paymenter.zip`.
   (Or copy the `CryptoPayr` folder to `extensions/Gateways/CryptoPayr` on your server.)
2. Go to **Admin → Gateways**, create a new gateway and pick **CryptoPayr**.
3. Paste your live API key from the CryptoPayr dashboard (**Developers → API keys**) and save.

That's it. On any invoice your clients can now choose **CryptoPayr**, pick a coin and pay.
The invoice is marked paid automatically once the payment is confirmed.

## Good to know

- Your Paymenter site must be reachable over HTTPS, so CryptoPayr can send the payment confirmation.
- Payments are made in the invoice's currency. Use a currency your CryptoPayr account accepts (USD, EUR and the other currencies on your checkout).
- Refunds are issued from your CryptoPayr dashboard.
- Each payment is confirmed with CryptoPayr before it is recorded, and a payment is never recorded twice.
- If you accept underpayments in CryptoPayr and a client pays a little short, only the amount that arrived is recorded. The invoice stays partly unpaid with the rest due.

## Changelog

**1.1.0** — a payment accepted short (CryptoPayr underpayment tolerance) is recorded at the amount received instead of the full invoice, so the invoice keeps the rest as due.

**1.0.0** — initial release.

Help: https://cryptopayr.com/plugin/paymenter · support@cryptopayr.com
