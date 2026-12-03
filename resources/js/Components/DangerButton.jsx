import { dangerButtonClass } from '@/Components/buttonStyles';

export default function DangerButton({ className = '', disabled, children, ...props }) {
    return (
        <button
            {...props}
            className={`${dangerButtonClass} ${className}`}
            disabled={disabled}
            aria-disabled={disabled || undefined}
        >
            {children}
        </button>
    );
}
