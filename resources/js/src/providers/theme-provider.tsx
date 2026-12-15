import { createContext, useContext, useEffect, useState } from 'react';

const ThemeContext = createContext({ theme: 'light', setTheme: () => {} });

/**
 * Theme provider — applies `dark` class on <html>, persists to
 * localStorage, defaults to system preference.
 */
export function ThemeProvider({ children, defaultTheme = 'system' }) {
    const [theme, setTheme] = useState(
        () => localStorage.getItem('clinic-theme') || defaultTheme
    );

    useEffect(() => {
        const root = document.documentElement;
        const resolved =
            theme === 'system'
                ? window.matchMedia('(prefers-color-scheme: dark)').matches
                    ? 'dark'
                    : 'light'
                : theme;

        root.classList.remove('light', 'dark');
        root.classList.add(resolved);
        localStorage.setItem('clinic-theme', theme);
    }, [theme]);

    return (
        <ThemeContext.Provider value={{ theme, setTheme }}>
            {children}
        </ThemeContext.Provider>
    );
}

export const useTheme = () => useContext(ThemeContext);
