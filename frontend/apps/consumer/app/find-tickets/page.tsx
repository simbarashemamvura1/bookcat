import type { Metadata } from 'next';
import FindTicketsForm from './FindTicketsForm';

export const metadata: Metadata = {
  title: 'Find my tickets',
};

export default function FindTicketsPage() {
  return (
    <main className="mx-auto max-w-md px-4 py-8">
      <FindTicketsForm />
    </main>
  );
}