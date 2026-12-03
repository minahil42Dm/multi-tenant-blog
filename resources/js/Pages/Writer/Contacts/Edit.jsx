import WriterLayout from '@/Layouts/WriterLayout';
import { Head } from '@inertiajs/react';
import Form from './Form';

export default function Edit({ contact, tags }) {
    return (
        <WriterLayout
            header={
                <h1 className="break-words text-xl font-semibold text-slate-900">Edit {contact.name}</h1>
            }
        >
            <Head title={`Edit ${contact.name}`} />

            <div className="px-4 py-8 sm:px-6">
                <div className="mx-auto max-w-3xl rounded-xl border border-slate-200 bg-white p-6 shadow-sm sm:px-6 sm:p-8">
                    <Form mode="edit" contact={contact} tags={tags} />
                </div>
            </div>
        </WriterLayout>
    );
}
