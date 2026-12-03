import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import WriterLayout from '@/Layouts/WriterLayout';
import { Head, useForm, usePage } from '@inertiajs/react';

export default function Edit({ profile }) {
    const area = usePage().props.auth.area;
    const { data, setData, put, processing, errors } = useForm({
        name: profile.name,
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const submit = (event) => {
        event.preventDefault();
        put(route(`${area}.profile.update`));
    };

    return (
        <WriterLayout header={<h1 className="text-xl font-semibold text-slate-900">Profile</h1>}>
            <Head title="Profile" />
            <div className="py-8">
                <div className="mx-auto max-w-2xl px-4 sm:px-6">
                    <form onSubmit={submit} className="space-y-6 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                        <div>
                            <InputLabel htmlFor="name" value="Name" />
                            <TextInput
                                id="name"
                                className="mt-1 block w-full"
                                value={data.name}
                                onChange={(event) => setData('name', event.target.value)}
                            />
                            <InputError className="mt-2" message={errors.name} />
                        </div>
                        <div>
                            <InputLabel value="Email" />
                            <p className="mt-1 text-sm text-gray-700">{profile.email}</p>
                        </div>
                        <div>
                            <InputLabel htmlFor="current_password" value="Current password" />
                            <TextInput
                                id="current_password"
                                type="password"
                                className="mt-1 block w-full"
                                value={data.current_password}
                                onChange={(event) => setData('current_password', event.target.value)}
                                autoComplete="current-password"
                            />
                            <InputError className="mt-2" message={errors.current_password} />
                        </div>
                        <div>
                            <InputLabel htmlFor="password" value="New password" />
                            <TextInput
                                id="password"
                                type="password"
                                className="mt-1 block w-full"
                                value={data.password}
                                onChange={(event) => setData('password', event.target.value)}
                                autoComplete="new-password"
                            />
                            <InputError className="mt-2" message={errors.password} />
                        </div>
                        <div>
                            <InputLabel htmlFor="password_confirmation" value="Confirm password" />
                            <TextInput
                                id="password_confirmation"
                                type="password"
                                className="mt-1 block w-full"
                                value={data.password_confirmation}
                                onChange={(event) => setData('password_confirmation', event.target.value)}
                                autoComplete="new-password"
                            />
                        </div>
                        <PrimaryButton disabled={processing}>{processing ? 'Saving…' : 'Save profile'}</PrimaryButton>
                    </form>
                </div>
            </div>
        </WriterLayout>
    );
}
