import WriterLayout from '@/Layouts/WriterLayout';
import Form from '@/Pages/Writer/Users/Form';
import { Head } from '@inertiajs/react';

export default function Create({ roles }) {
    return (
        <WriterLayout
            header={
                <h1 className="text-xl font-semibold text-slate-900">Add user</h1>
            }
        >
            <Head title="Add user" />

            <div className="py-12">
                <div className="mx-auto max-w-7xl sm:px-6 lg:px-8">
                    <div className="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                        <Form mode="create" roles={roles} />
                    </div>
                </div>
            </div>
        </WriterLayout>
    );
}
