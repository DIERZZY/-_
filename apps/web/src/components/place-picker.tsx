"use client";

import { MapPin } from "lucide-react";
import { useEffect, useId, useState, type KeyboardEvent } from "react";
import { useApi } from "@/lib/api";
import type { Place, Rows } from "@/lib/types";

export function PlacePicker({ label, value, onChange, placeholder = "Введите город" }: {
  label: string;
  value: Place | null;
  onChange: (place: Place | null) => void;
  placeholder?: string;
}) {
  const id = useId();
  const [query, setQuery] = useState("");
  const [debounced, setDebounced] = useState("");
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(-1);
  const text = value?.name ?? query;

  useEffect(() => {
    const timer = setTimeout(() => setDebounced(query.trim()), 155);
    return () => clearTimeout(timer);
  }, [query]);

  const { data, loading } = useApi<Rows<Place>>(open ? "/places?q=" + encodeURIComponent(debounced) : null);
  const options = debounced === query.trim() ? data?.data ?? [] : [];
  const popup = open && options.length > 0;

  function choose(place: Place) {
    onChange(place);
    setQuery(place.name);
    setOpen(false);
    setActive(-1);
  }

  function keydown(event: KeyboardEvent<HTMLInputElement>) {
    if (event.key === "Escape") {
      setOpen(false);
      setActive(-1);
    } else if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      setOpen(true);
      const step = event.key === "ArrowDown" ? 1 : -1;
      setActive((position) => {
        if (!options.length) return -1;
        if (position < 0) return step > 0 ? 0 : options.length - 1;
        return (position + step + options.length) % options.length;
      });
    } else if (event.key === "Enter" && popup && options[active]) {
      event.preventDefault();
      choose(options[active]);
    }
  }

  return <div className="place-picker">
    <label className="field" htmlFor={id}>
      <span className="field-label">{label}</span>
      <span className="input-icon">
        <MapPin size={17} aria-hidden="true" />
        <input id={id} type="text" className="input" role="combobox" autoComplete="off" maxLength={80}
          aria-autocomplete="list" aria-expanded={popup} aria-controls={id + "-options"}
          aria-activedescendant={popup && active >= 0 ? id + "-" + active : undefined}
          placeholder={placeholder} value={text}
          onFocus={() => { setOpen(true); setActive(-1); }}
          onBlur={() => setOpen(false)}
          onChange={(event) => { setQuery(event.target.value); setOpen(true); setActive(-1); onChange(null); }}
          onKeyDown={keydown} />
      </span>
    </label>
    <div id={id + "-options"} role="listbox" aria-label={label + ", варианты"} className="place-options" hidden={!popup}>
      {options.map((place, index) => <div key={place.id} id={id + "-" + index} role="option" aria-selected={index === active} className="place-option"
        onMouseDown={(event) => event.preventDefault()} onClick={() => choose(place)}>
        <strong>{place.name}</strong><span className="muted small">{place.region}</span>
      </div>)}
    </div>
    {open && !loading && debounced.length > 1 && options.length === 0 && <span className="small muted" role="status">Города не найдены</span>}
  </div>;
}
