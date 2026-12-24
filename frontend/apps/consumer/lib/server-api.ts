import type { EventInfo, SaleState } from '@/lib/api';

const ORIGIN = process.env.API_ORIGIN ?? 'http://127.0.0.1:8000';

/** One card on the homepage. */
export type EventSummary = {
  slug: string;
  title: string;
  category: string | null;
  startsAt: string | null;
  currency: string;
  isFree: boolean;
  organizer: { name: string };
  venue: { name: string; city: string; region: string; timezone: string } | null;
  priceFromCents: number | null;
  saleState: SaleState;
};

/**
 * Server-side fetch for the event page. Cached for 15 seconds, because this call comes from the
 * Next server: every visitor would otherwise share one IP address under Laravel's rate limit.
 * The client component keeps the sale state fresh by polling.
 */
export async function fetchEvent(slug: string): Promise<EventInfo | null> {
  const res = await fetch(`${ORIGIN}/api/v1/events/${encodeURIComponent(slug)}`, {
    headers: { Accept: 'application/json' },
    next: { revalidate: 15 },
  });

  if (res.status === 404) {
    return null;
  }
  if (!res.ok) {
    throw new Error(`Event request failed (${res.status})`);
  }

  return ((await res.json()) as { event: EventInfo }).event;
}

/** The homepage list, cached for 15 seconds for the same reason. Returns null if the list cannot be loaded. */
export async function fetchEvents(): Promise<EventSummary[] | null> {
  try {
    const res = await fetch(`${ORIGIN}/api/v1/events`, {
      headers: { Accept: 'application/json' },
      next: { revalidate: 15 },
    });

    if (!res.ok) {
      return null;
    }

    return ((await res.json()) as { events: EventSummary[] }).events;
  } catch {
    return null;
  }
}
