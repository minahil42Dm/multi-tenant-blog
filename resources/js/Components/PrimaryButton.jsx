import { primaryButtonClass } from '@/Components/buttonStyles';

export default function PrimaryButton({ className = '', disabled, children, ...props }) {
    return (
        <button
            {...props}
            className={`${primaryButtonClass} ${className}`}
            disabled={disabled}
            aria-disabled={disabled || undefined}
        >
            {children}
        </button>
    );
}
