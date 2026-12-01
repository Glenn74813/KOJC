import { SVGAttributes } from 'react';

/** Simple QR-style mark for KOJC EMS. */
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg {...props} viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <path d="M3 3h7v7H3V3zm2 2v3h3V5H5zm9-2h7v7h-7V3zm2 2v3h3V5h-3zM3 14h7v7H3v-7zm2 2v3h3v-3H5zm9-2h3v3h-3v-3zm4 4h3v3h-3v-3zm-4 2h2v1h-2v-1zm5-6h2v2h-2v-2z" />
        </svg>
    );
}
