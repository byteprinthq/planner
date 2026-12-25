import { Select } from '@pterodactyl/sdk';
import { useState } from 'react';
import { Field } from './ui';
import { here, zones } from './time';
import { useWords } from './words';

const KEY = 'planner-zone';
const saved = () => {
    try {
        const zone = localStorage.getItem(KEY);
        return zone && zones('').includes(zone) ? zone : here();
    } catch {
        return here();
    }
};

/** The time zone the times are shown in: the one of the reader's device, or another one, remembered on this device. */
export function useZone(): readonly [string, (zone: string) => void] {
    const [zone, setZone] = useState(saved);
    return [
        zone,
        (next) => {
            setZone(next);
            try {
                next === here() ? localStorage.removeItem(KEY) : localStorage.setItem(KEY, next);
            } catch {
                // It then holds until the page is left.
            }
        },
    ];
}

export function ZoneField({ zone, onZone }: { zone: string; onZone: (zone: string) => void }) {
    const { t } = useWords();
    return <Field label={t('zone')}>{(id) => <Select id={id} value={zone} options={zones(zone).map((one) => ({ value: one, label: one }))} onChange={(next) => onZone(String(next))} />}</Field>;
}
