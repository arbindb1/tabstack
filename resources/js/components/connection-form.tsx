import { Link, useForm } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useState } from 'react';
import type { FormEventHandler, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { index, test } from '@/routes/connections';

export type ConnectionFormValues = {
    name: string;
    driver: 'mysql' | 'pgsql' | 'sqlite';
    host: string;
    port: string;
    database: string;
    username: string;
    password: string;
};

const inputClass =
    'h-8 w-full min-w-0 rounded border border-ts-control bg-ts-app px-2 text-sm text-ts-text outline-none focus:border-ts-focus focus:ring-1 focus:ring-ts-focus';

const buttonClass =
    'h-8 min-w-20 rounded border px-3 text-sm outline-none focus-visible:ring-2 focus-visible:ring-ts-focus disabled:opacity-50';

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export function ConnectionDialog({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <div className="flex flex-1 items-center justify-center bg-ts-app p-4 text-ts-text">
            <section className="w-full max-w-lg overflow-hidden rounded-lg border border-ts-hairline bg-ts-card">
                <header className="flex items-center justify-between border-b border-ts-hairline bg-ts-grid-header py-1.5 pr-2 pl-4">
                    <h1 className="text-sm font-semibold">{title}</h1>
                    <Link
                        href={index()}
                        aria-label="Close and return to connections"
                        className="rounded p-1 text-ts-text-muted outline-none hover:text-ts-text focus-visible:ring-2 focus-visible:ring-ts-focus"
                    >
                        <X className="size-4" />
                    </Link>
                </header>
                {children}
            </section>
        </div>
    );
}

function Field({
    id,
    label,
    error,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="grid items-start gap-x-3 gap-y-1 sm:grid-cols-[6rem_minmax(0,1fr)]">
            <label
                htmlFor={id}
                className="text-xs text-ts-text-muted sm:pt-2 sm:text-right"
            >
                {label}
            </label>
            <div className="min-w-0 space-y-1">
                {children}
                <InputError
                    message={error}
                    className="text-xs text-ts-danger"
                />
            </div>
        </div>
    );
}

export default function ConnectionForm({
    connection,
    submitUrl,
    method,
}: {
    connection?: Partial<ConnectionFormValues>;
    submitUrl: string;
    method: 'post' | 'put';
}) {
    const { data, setData, errors, processing, submit } =
        useForm<ConnectionFormValues>({
            name: connection?.name ?? '',
            driver: connection?.driver ?? 'mysql',
            host: connection?.host ?? '',
            port: connection?.port ?? '',
            database: connection?.database ?? '',
            username: connection?.username ?? '',
            password: connection?.password ?? '',
        });

    const [testing, setTesting] = useState(false);
    const [testResult, setTestResult] = useState<'success' | 'failure' | null>(
        null,
    );

    const isSqlite = data.driver === 'sqlite';

    const handleSubmit: FormEventHandler = (e) => {
        e.preventDefault();
        submit(method, submitUrl);
    };

    const handleTestConnection = async () => {
        setTesting(true);
        setTestResult(null);

        try {
            const response = await fetch(test.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify(data),
            });

            const body: { success: boolean } = await response.json();
            setTestResult(body.success ? 'success' : 'failure');
        } catch {
            setTestResult('failure');
        } finally {
            setTesting(false);
        }
    };

    return (
        <form onSubmit={handleSubmit}>
            <div className="space-y-3 p-4">
                <Field id="name" label="Name" error={errors.name}>
                    <input
                        id="name"
                        className={inputClass}
                        value={data.name}
                        onChange={(e) => setData('name', e.target.value)}
                        required
                    />
                </Field>

                <Field id="driver" label="Driver" error={errors.driver}>
                    <select
                        id="driver"
                        name="driver"
                        className={inputClass}
                        value={data.driver}
                        onChange={(e) =>
                            setData(
                                'driver',
                                e.target
                                    .value as ConnectionFormValues['driver'],
                            )
                        }
                    >
                        <option value="mysql">MySQL</option>
                        <option value="pgsql">PostgreSQL</option>
                        <option value="sqlite">SQLite</option>
                    </select>
                </Field>

                {!isSqlite && (
                    <Field
                        id="host"
                        label="Host"
                        error={errors.host ?? errors.port}
                    >
                        <div className="flex items-center gap-2">
                            <input
                                id="host"
                                className={inputClass}
                                value={data.host}
                                onChange={(e) =>
                                    setData('host', e.target.value)
                                }
                            />
                            <label
                                htmlFor="port"
                                className="text-xs text-ts-text-muted"
                            >
                                Port
                            </label>
                            <input
                                id="port"
                                inputMode="numeric"
                                className={`${inputClass} max-w-20`}
                                value={data.port}
                                onChange={(e) =>
                                    setData('port', e.target.value)
                                }
                            />
                        </div>
                    </Field>
                )}

                {!isSqlite && (
                    <>
                        <Field
                            id="username"
                            label="Username"
                            error={errors.username}
                        >
                            <input
                                id="username"
                                className={inputClass}
                                value={data.username}
                                onChange={(e) =>
                                    setData('username', e.target.value)
                                }
                            />
                        </Field>

                        <Field
                            id="password"
                            label="Password"
                            error={errors.password}
                        >
                            <input
                                id="password"
                                type="password"
                                className={inputClass}
                                value={data.password}
                                onChange={(e) =>
                                    setData('password', e.target.value)
                                }
                            />
                        </Field>
                    </>
                )}

                <Field
                    id="database"
                    label={isSqlite ? 'File path' : 'Database'}
                    error={errors.database}
                >
                    <input
                        id="database"
                        className={inputClass}
                        value={data.database}
                        onChange={(e) => setData('database', e.target.value)}
                        required
                    />
                </Field>
            </div>

            <div className="flex flex-wrap items-center justify-end gap-2 border-t border-ts-hairline px-4 py-3">
                <p role="status" className="mr-auto text-xs">
                    {testResult === 'success' && (
                        <span className="text-ts-success">
                            Connection succeeded
                        </span>
                    )}
                    {testResult === 'failure' && (
                        <span className="text-ts-danger">
                            Connection failed. Check the details and try again.
                        </span>
                    )}
                </p>

                <button
                    type="button"
                    disabled={testing}
                    onClick={handleTestConnection}
                    className={`${buttonClass} border-ts-control hover:bg-ts-grid-header`}
                >
                    {testing ? 'Testing…' : 'Test'}
                </button>

                <button
                    type="submit"
                    disabled={processing}
                    className={`${buttonClass} border-ts-pill-active bg-ts-pill-active text-ts-on-accent hover:bg-ts-row-selected`}
                >
                    Save
                </button>
            </div>
        </form>
    );
}
