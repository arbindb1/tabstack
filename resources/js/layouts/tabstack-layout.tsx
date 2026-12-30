import type { ReactNode } from 'react';

export default function TabStackLayout({ children }: { children: ReactNode }) {
    return (
        <main className="flex min-h-screen flex-col bg-ts-workspace text-ts-text">
            {children}
        </main>
    );
}
