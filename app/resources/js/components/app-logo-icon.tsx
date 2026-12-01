import { type ImgHTMLAttributes } from 'react';

/** Kingdom of Jesus Christ (KJC) logo, served from /kjc-logo.png. */
export default function AppLogoIcon({ className, ...props }: ImgHTMLAttributes<HTMLImageElement>) {
    return <img src="/kjc-logo.png" alt="KJC" className={`object-contain ${className ?? ''}`} {...props} />;
}
