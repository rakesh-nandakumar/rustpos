import { createContext } from 'react';

/** Where `$get('name')` looks: the state path of the schema, or of the repeater's row. */
export const ContainerPath = createContext('data');
