# Expo Stripe Terminal Tap to Pay example

This example contains a React Native screen for an Expo app that lets an approved Stripe Connect merchant initialize Tap to Pay on iPhone and collect a card-present payment through Stripe Terminal.

## Files

- `TapToPayMerchantScreen.tsx` - self-contained screen plus `StripeTerminalProvider` wrapper.

## Expected app setup

Install Stripe Terminal in the Expo app:

```bash
npx expo install @stripe/stripe-terminal-react-native
```

Tap to Pay on iPhone requires:

- A development and distribution entitlement from Apple for `com.apple.developer.proximity-reader.payment.acceptance`.
- A development build or EAS build. It will not run in Expo Go because the Terminal SDK uses native code and iOS entitlements.
- A supported iPhone and iOS version.
- A Stripe Connect account that has completed onboarding and is approved for the relevant capabilities.
- A Stripe Terminal location ID for the merchant.

## Backend contract

The example assumes the Expo app talks to your backend, not directly to Stripe secret-key APIs.

### `POST /stripe-terminal/connection-token`

Request:

```json
{
	"connectedAccountId": "acct_..."
}
```

Response:

```json
{
	"secret": "pst_..."
}
```

Create the connection token server-side with the connected account context.

### `POST /stripe-terminal/payment-intents`

Request:

```json
{
	"amount": 2500,
	"connectedAccountId": "acct_...",
	"currency": "usd",
	"locationId": "tml_...",
	"paymentMethodTypes": [ "card_present" ]
}
```

Response:

```json
{
	"id": "pi_...",
	"clientSecret": "pi_..._secret_..."
}
```

Create a PaymentIntent for Terminal with `card_present`. Add other Terminal-supported payment method types for QR-based payment methods only where Stripe supports them for the merchant country and currency.
