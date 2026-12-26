'use client';

import { useState, type FormEvent } from 'react';
import { useRouter } from 'next/navigation';
import { loadStripe } from '@stripe/stripe-js';
import { Elements, PaymentElement, useElements, useStripe } from '@stripe/react-stripe-js';

const publishableKey = process.env.NEXT_PUBLIC_STRIPE_PUBLISHABLE_KEY;
const stripePromise = publishableKey ? loadStripe(publishableKey) : null;

type Props = { clientSecret: string; reference: string; totalLabel: string };

/** Stripe's card form, inside our page. The card details go straight to Stripe and never touch our server. */
export default function StripePayment({ clientSecret, reference, totalLabel }: Props) {
  if (!stripePromise) {
    return <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">Card payment is not set up yet (the publishable key is missing).</p>;
  }

  return (
    <Elements stripe={stripePromise} options={{ clientSecret }}>
      <PayForm reference={reference} totalLabel={totalLabel} />
    </Elements>
  );
}

function PayForm({ reference, totalLabel }: { reference: string; totalLabel: string }) {
  const stripe = useStripe();
  const elements = useElements();
  const router = useRouter();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const submit = async (event: FormEvent) => {
    event.preventDefault();

    if (!stripe || !elements || busy) return;

    setBusy(true);
    setError(null);

    const result = await stripe.confirmPayment({
      elements,
      // Only used by payment methods that leave the page (a bank redirect, for example). Cards stay here.
      confirmParams: { return_url: `${window.location.origin}/orders/${reference}` },
      redirect: 'if_required',
    });

    if (result.error) {
      // A declined card lands here. The buyer can fix the details or try another card.
      setError(result.error.message ?? 'Your payment could not be completed. Please try again.');
      setBusy(false);
      return;
    }

    // Paid, or still being confirmed. The order page waits for Stripe's confirmation and then shows the tickets.
    router.push(`/orders/${reference}`);
  };

  return (
    <form onSubmit={submit} className="space-y-3">
      <PaymentElement />

      {error && (
        <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
          {error}
        </p>
      )}

      <button
        type="submit"
        disabled={!stripe || !elements || busy}
        className="w-full rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
      >
        {busy ? 'Processing...' : `Pay ${totalLabel}`}
      </button>
    </form>
  );
}