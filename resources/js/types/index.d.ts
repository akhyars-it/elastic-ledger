export interface User {
    id: number;
    name: string;
    email: string;
    email_verified_at?: string;
}

export type PageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    auth: {
        user: User;
    };
    /** 'android' / 'ios' inside the NativePHP app, null in a normal browser. */
    nativePlatform: 'android' | 'ios' | null;
    flash: {
        success: string | null;
        error: string | null;
    };
};
