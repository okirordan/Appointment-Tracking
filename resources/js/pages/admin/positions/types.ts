export interface Option {
    id: number;
    label: string;
    detail?: string;
    /** For an officer: the post they hold now, if any. */
    holds?: string | null;
}

export interface PositionFormOptions {
    units: Option[];
    roles: Option[];
    levels: Option[];
}

export interface PositionRecord {
    id: number;
    title: string;
    official_title: string | null;
    abbreviation: string | null;
    suggested_abbreviation: string | null;
    organizational_unit_id: number | null;
    office: string | null;
    department: string | null;
    role_id: number | null;
    role: string | null;
    supervisor_position_id: number | null;
    supervisor: string | null;
    hierarchy_level: number;
    level: string;
    is_head: boolean;
    capacity: number | null;
    active: boolean;
}
