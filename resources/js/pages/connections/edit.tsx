import { Head } from '@inertiajs/react';
import ConnectionForm, { ConnectionDialog } from '@/components/connection-form';
import { index, update } from '@/routes/connections';

type Connection = {
    id: number;
    name: string;
    driver: 'mysql' | 'pgsql' | 'sqlite';
    host: string | null;
    port: string | null;
    database: string;
    username: string | null;
};

export default function EditConnection({
    connection,
}: {
    connection: Connection;
}) {
    return (
        <>
            <Head title="Edit connection" />

            <ConnectionDialog title="Edit connection">
                <ConnectionForm
                    connection={{
                        name: connection.name,
                        driver: connection.driver,
                        host: connection.host ?? '',
                        port: connection.port ?? '',
                        database: connection.database,
                        username: connection.username ?? '',
                        password: '',
                    }}
                    submitUrl={update.url(connection.id)}
                    method="put"
                />
            </ConnectionDialog>
        </>
    );
}

EditConnection.layout = {
    breadcrumbs: [
        { title: 'Connections', href: index() },
        { title: 'Edit', href: '' },
    ],
};
