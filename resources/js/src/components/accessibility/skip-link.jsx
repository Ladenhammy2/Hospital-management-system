/** Skip-to-content link — first element in the layout for keyboard users. */
export function SkipLink({ target = '#main-content' }) {
    return (
        <a
            href={target}
            className="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-50 focus:rounded-md focus:bg-primary focus:px-4 focus:py-2 focus:text-primary-foreground"
        >
            Skip to main content
        </a>
    );
}
