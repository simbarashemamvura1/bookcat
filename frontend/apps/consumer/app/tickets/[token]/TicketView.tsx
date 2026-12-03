'use client';

import Link from 'next/link';
import { useEffect, useState } from 'react';
import { QRCodeSVG } from 'qrcode.react';
import { api, ApiError, type TicketInfo } from '@/lib/api';
import { formatEventDate, prettySeatKey } from '@/lib/format';

type View = 'loading' | 'ready' | 'missing' | 'error';

export default function TicketView({ token }: { token: string }) {
  const [ticket, setTicket] = useState<TicketInfo | null>(null);
  const [view, setView] = useState<View>('loading');

  useEffect(() => {
    let cancelled = false;

    api
      .ticket(token)
      .then((next) => {
        if (cancelled) return;
        setTicket(next);
        setView('ready');
      })
      .catch((e) => {
        if (cancelled) return;
        setView(e instanceof ApiError && e.status === 404 ? 'missing' : 'error');
      });

    return () => {
      cancelled = true;
    };
  }, [token]);

  const card = 'rounded-xl border border-neutral-200 bg-white p-6 text-neutral-900 shadow-sm';

  if (view === 'loading') {
    return <p className={card}>Loading your ticket...</p>;
  }
  if (view === 'missing') {
    return (
      <div className={card}>
        <h1 className="text-xl font-semibold">We can&apos;t find this ticket</h1>
        <p className="mt-2 text-sm text-neutral-600">
          The link may be incomplete, or the ticket is no longer valid.{' '}
          <Link href="/find-tickets" className="font-medium text-neutral-900 underline">
            Find my tickets
          </Link>
        </p>
      </div>
    );
  }
  if (view === 'error' || !ticket) {
    return <p className={card}>Something went wrong loading your ticket. Please refresh the page.</p>;
  }

  const { event } = ticket;
  const venueLine = event.venue
    ? [event.venue.name, event.venue.addressLine, event.venue.city, event.venue.region].filter(Boolean).join(', ')
    : null;

  return (
    <div className={card}>
      <p className="text-xs uppercase tracking-wide text-neutral-500">{event.organizer ?? 'Event'}</p>
      <h1 className="mt-1 text-2xl font-bold">{event.title}</h1>
      {event.startsAt && <p className="mt-2 text-sm">{formatEventDate(event.startsAt, event.timezone)}</p>}
      {venueLine && <p className="text-sm text-neutral-600">{venueLine}</p>}

      <div className="mt-5 border-t border-neutral-200 pt-5">
        <p className="text-xs uppercase tracking-wide text-neutral-500">{ticket.seat ? prettySeatKey(ticket.seat) : 'Entry'}</p>
        <p className="text-lg font-semibold">{ticket.attendeeName}</p>

        {ticket.status === 'valid' && ticket.token ? (
          <>
            <div className="mt-4 flex justify-center rounded-lg bg-white p-3">
              <QRCodeSVG value={ticket.token} size={220} level="M" />
            </div>
            <p className="mt-3 text-center text-xs text-neutral-500">Show this QR code at the door. Each code works once.</p>
          </>
        ) : (
          <p className="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-800">This ticket was refunded and can no longer be used.</p>
        )}
      </div>
    </div>
  );
}