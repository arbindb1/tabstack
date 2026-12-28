import { Link } from '@inertiajs/react';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    return (
        <div className="dark ts-auth flex min-h-svh items-center justify-center bg-ts-workspace p-4 text-ts-text">
            <main className="w-full max-w-sm rounded-lg border border-[#3d3d3d] bg-ts-card p-6 sm:p-8">
                <Link
                    href={home()}
                    className="mx-auto flex w-fit items-center gap-2 rounded-sm outline-none focus-visible:ring-2 focus-visible:ring-ts-focus"
                >
                    <span aria-hidden="true" className="flex flex-col gap-0.5">
                        <span className="h-1 w-3 rounded-t-sm bg-ts-focus" />
                        <span className="h-1 w-5 rounded-[1px] bg-ts-pill-active" />
                        <span className="h-1 w-5 rounded-[1px] bg-ts-row-selected" />
                    </span>
                    <span className="text-sm font-semibold">TabStack</span>
                </Link>

                <div className="mt-6 mb-6 space-y-1.5 text-center">
                    <h1 className="text-lg font-semibold">{title}</h1>
                    {description && (
                        <p className="text-sm text-ts-text-muted">
                            {description}
                        </p>
                    )}
                </div>

                {children}
            </main>
        </div>
    );
}
