import { usePage } from '@inertiajs/react';

/** A1.10 — print-template furniture. Both components render nothing
 *  when `template` is null (no configured row) so a page's built-in
 *  layout stays exactly as it was. The logo streams through the
 *  authorised route carried on `tenant.company.logo_url` (S-17). */
export function PrintLetterhead({ template }) {
    const { tenant } = usePage().props;
    const logo = tenant?.company?.logo_url;

    // No configured template → still head the document with the
    // company logo (uploaded at A1.11); nothing renders without one.
    if (!template) {
        return logo ? (
            <div className="mb-4 text-center">
                <img src={logo} alt={tenant?.company?.name ?? 'Logo'} className="mx-auto h-14 object-contain" />
            </div>
        ) : null;
    }

    return (
        <div className="mb-4 text-center">
            {template.show_logo && logo && (
                <img src={logo} alt={tenant?.company?.name ?? 'Logo'} className="mx-auto mb-2 h-14 object-contain" />
            )}
            {template.header_line && (
                <div className="text-sm text-muted-foreground">{template.header_line}</div>
            )}
        </div>
    );
}

export function PrintFootnote({ template }) {
    if (!template) return null;

    return (
        <div className="mt-6 text-center text-xs text-muted-foreground">
            {template.footer_line && <p>{template.footer_line}</p>}
            {template.terms_text && (
                <p className="mt-1 whitespace-pre-line">{template.terms_text}</p>
            )}
        </div>
    );
}
