/** What a screen needs from the page around it: requests, redirects and downloads. */
import { createContext } from 'react';
import type { Host } from './store';

export const inert: Host = {
    send: () => Promise.reject(new Error('This screen has no server')),
    redirect: () => {},
    download: () => {},
    script: () => {},
    dispatch: () => {},
};

export const HostContext = createContext<Host>(inert);
