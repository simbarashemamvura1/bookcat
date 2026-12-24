import type { Metadata } from "next";
import Link from "next/link";
import { Geist, Geist_Mono } from "next/font/google";
import "./globals.css";

const geistSans = Geist({
  variable: "--font-geist-sans",
  subsets: ["latin"],
});

const geistMono = Geist_Mono({
  variable: "--font-geist-mono",
  subsets: ["latin"],
});

export const metadata: Metadata = {
  title: { default: "Bookcat", template: "%s | Bookcat" },
  description: "Find events and book your seats.",
};

export default function RootLayout({ children }: LayoutProps<"/">) {
  return (
    <html
      lang="en"
      className={`${geistSans.variable} ${geistMono.variable} h-full antialiased`}
    >
      <body className="min-h-full flex flex-col">
        <header className="border-b border-neutral-200/60">
          <nav
            aria-label="Main"
            className="mx-auto flex w-full max-w-6xl items-center justify-between px-4 py-3"
          >
            <Link href="/" className="text-lg font-bold">
              Bookcat
            </Link>
            <Link href="/find-tickets" className="text-sm underline-offset-2 hover:underline">
              Find my tickets
            </Link>
          </nav>
        </header>
        {children}
      </body>
    </html>
  );
}
