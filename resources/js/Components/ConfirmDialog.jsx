import DangerButton from '@/Components/DangerButton';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';

export default function ConfirmDialog({
    show,
    title,
    children,
    confirmLabel = 'Confirm',
    tone = 'danger',
    processing = false,
    onClose,
    onConfirm,
}) {
    const ConfirmButton = tone === 'danger' ? DangerButton : PrimaryButton;

    return (
        <Modal show={show} maxWidth="md" onClose={processing ? () => {} : onClose}>
            <form
                className="p-6"
                onSubmit={(event) => {
                    event.preventDefault();
                    onConfirm();
                }}
            >
                <h2 className="text-base font-semibold text-slate-900">{title}</h2>
                <div className="mt-2 text-sm leading-6 text-slate-600">{children}</div>
                <div className="mt-6 flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
                    <SecondaryButton type="button" onClick={onClose} disabled={processing}>
                        Cancel
                    </SecondaryButton>
                    <ConfirmButton type="submit" disabled={processing}>
                        {processing ? 'Working…' : confirmLabel}
                    </ConfirmButton>
                </div>
            </form>
        </Modal>
    );
}
