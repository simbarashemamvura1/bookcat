'use client';

import { useState, type FormEvent } from 'react';
import { api, ApiError } from '@/lib/api';
import { describeError } from '@/lib/messages';

type State = 'idle' | 'sending' | 'sent';

export default function FindTicketsForm() {
  const [email, setEmail] = useState('');
  const [state, setState] = useState<State>('idle');
  const [error, setError] = useState<string | null>(null);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setError(null);
    setState('sending');

    try {
      await api.findTickets(email.trim());
      setState('sent');
    } catch (e) {
      setState('idle');
      setError(e instanceof ApiError && e.code === 'validation_failed' ? 'Enter a valid email address.' : describeError(e));
    }
  };

  const card = 'rounded-xl border border-neutral-200 bg-white p-6 text-neutral-900 shadow-sm';

  if (state === 'sent') {
    return (
      <div className={card}>
        <h1 className="text-xl font-semibold">Check your email</h1>
        <p className="mt-2 text-sm text-neutral-600">
          If we have upcoming tickets for that address, we have just emailed you links to them. It can take a minute, and it may land in
          your spam folder.
        </p>
      </div>
    );
  }

  return (
    <form onSubmit={submit} className={card}>
      <h1 className="text-xl font-semibold">Find my tickets</h1>
      <p className="mt-2 text-sm text-neutral-600">
        Enter the email address you used to buy tickets, or the one a friend used to book one for you. We will email you links to your upcoming tickets.
      </p>

      <label htmlFor="email" className="mt-4 block text-sm font-medium">
        Email address
      </label>
      <input
        id="email"
        type="email"
        required
        autoComplete="email"
        value={email}
        onChange={(e) => setEmail(e.target.value)}
        className="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm text-neutral-900"
      />
      {error && <p className="mt-2 text-sm text-red-700">{error}</p>}

      <button
        type="submit"
        disabled={state === 'sending'}
        className="mt-4 w-full rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white disabled:opacity-60"
      >
        {state === 'sending' ? 'Sending...' : 'Email me my tickets'}
      </button>
    </form>
  );
}