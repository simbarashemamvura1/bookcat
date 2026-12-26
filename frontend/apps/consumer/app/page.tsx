import Link from 'next/link';
import { fetchEvents, type EventSummary } from '@/lib/server-api';
import { formatMoney } from '@/lib/format';

// Always built when someone asks for it, never when the site is built (the API is not up then).
export const dynamic = 'force-dynamic';

/** "Thu, Dec 17, 10:33 PM", in the venue's own time zone so every visitor reads the same time. */
function shortDate(iso: string, timeZone: string): string {
  return new Intl.DateTimeFormat('en-CA', {
    weekday: 'short',
    month: 'short',
    day: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    timeZone,
  }).format(new Date(iso));
}

function priceText(event: EventSummary): string | null {
  if (event.isFree || event.priceFromCents === 0) {
    return 'Free';
  }

  return event.priceFromCents !== null ? `From ${formatMoney(event.priceFromCents, event.currency)}` : null;
}

const STATE_BADGE: Record<EventSummary['saleState'], { text: string; className: string }> = {
  on_sale: { text: 'On sale', className: 'bg-emerald-100 text-emerald-800' },
  countdown: { text: 'Booking opens soon', className: 'bg-sky-100 text-sky-800' },
  paused: { text: 'Booking paused', className: 'bg-amber-100 text-amber-900' },
  sold_out: { text: 'Sold out', className: 'bg-neutral-200 text-neutral-700' },
};

function EventCard({ event }: { event: EventSummary }) {
  const badge = STATE_BADGE[event.saleState];
  const price = priceText(event);
  const place = event.venue ? [event.venue.name, event.venue.city].filter(Boolean).join(', ') : null;
  const when = event.startsAt ? shortDate(event.startsAt, event.venue?.timezone ?? 'America/Toronto') : null;

  return (
    <li>
      <Link
        href={`/events/${event.slug}`}
        className="block h-full rounded-xl border border-neutral-200 bg-white p-5 text-neutral-900 shadow-sm transition hover:border-neutral-400 hover:shadow focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-600"
      >
        <div className="flex items-start justify-between gap-3">
          <p className="text-xs uppercase tracking-wide text-neutral-500">{event.category ?? event.organizer.name}</p>
          <span className={`shrink-0 rounded-full px-2 py-0.5 text-xs font-medium ${badge.className}`}>{badge.text}</span>
        </div>

        <h2 className="mt-2 text-xl font-semibold leading-snug">{event.title}</h2>

        {when && <p className="mt-2 text-sm text-neutral-700">{when}</p>}
        {place && <p className="text-sm text-neutral-600">{place}</p>}
        {event.category && <p className="mt-1 text-xs text-neutral-500">By {event.organizer.name}</p>}

        {price && <p className="mt-4 text-sm font-semibold">{price}</p>}
      </Link>
    </li>
  );
}

export default async function Home() {
  const events = await fetchEvents();

  return (
    <main className="mx-auto w-full max-w-5xl px-4 py-10">
      <h1 className="text-3xl font-bold">Upcoming events</h1>
      <p className="mt-2 text-sm opacity-70">Pick an event, choose your seats and book in a few minutes.</p>

      {events === null ? (
        <div className="mt-8 rounded-xl border border-neutral-200 bg-white p-8 text-center text-neutral-900 shadow-sm">
          <p className="text-lg font-semibold">We can&apos;t load events right now</p>
          <p className="mt-1 text-sm text-neutral-600">Please refresh the page in a moment.</p>
        </div>
      ) : events.length === 0 ? (
        <div className="mt-8 rounded-xl border border-neutral-200 bg-white p-8 text-center text-neutral-900 shadow-sm">
          <p className="text-lg font-semibold">No upcoming events yet</p>
          <p className="mt-1 text-sm text-neutral-600">New events are added all the time. Check back soon.</p>
        </div>
      ) : (
        <ul className="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {events.map((event) => (
            <EventCard key={event.slug} event={event} />
          ))}
        </ul>
      )}
    </main>
  );
}
