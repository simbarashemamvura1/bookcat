import type { Metadata } from 'next';
import TicketView from './TicketView';

// A ticket link is a key, so keep it out of search engines and out of any Referer header.
export const metadata: Metadata = {
  title: 'Your ticket',
  robots: { index: false, follow: false },
  referrer: 'no-referrer',
};

export default async function TicketPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;

  return (
    <main className="mx-auto max-w-md px-4 py-8">
      <TicketView token={token} />
    </main>
  );
}