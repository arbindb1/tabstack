import { Head, usePage } from '@inertiajs/react';
import ConnectionForm, { ConnectionDialog } from '@/components/connection-form';
import type { ConnectionFormValues } from '@/components/connection-form';
import { index, store } from '@/routes/connections';

const DRIVERS: ConnectionFormValues['driver'][] = ['mysql', 'pgsql', 'sqlite'];

export default function CreateConnection() {
    const { url } = usePage();
    const requested = new URLSearchParams(url.split('?')[1]).get('driver');
    const driver = DRIVERS.find((key) => key === requested) ?? 'mysql';

    return (
        <>
            <Head title="New connection" />

            <ConnectionDialog title="New connection">
                <ConnectionForm
                    key={driver}
                    connection={{ driver }}
                    submitUrl={store.url()}
                    method="post"
                />
            </ConnectionDialog>
        </>
    );
}

CreateConnection.layout = {
    breadcrumbs: [
        { title: 'Connections', href: index() },
        { title: 'New', href: '' },
    ],
};
