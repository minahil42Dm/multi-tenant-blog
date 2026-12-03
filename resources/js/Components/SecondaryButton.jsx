import { secondaryButtonClass } from '@/Components/buttonStyles';

export default function SecondaryButton({
    type = 'button',
    className = '',
    disabled,
    children,
    ...props
}) {
    return (
        <button
            {...props}
            type={type}
            className={`${secondaryButtonClass} ${className}`}
            disabled={disabled}
            aria-disabled={disabled || undefined}
        >
            {children}
        </button>
    );
}
