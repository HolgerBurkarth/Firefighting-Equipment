-- Tauschregel je Merkmal eines Ausrüstungstyps (Merkmale, docs/PLAN-MERKMALE.md, 09.12.2026): match = herausgehende
-- und Ersatz haben das Merkmal beide oder beide nicht (bisheriges Verhalten, Standard), keep = hat die herausgehende
-- es, muss der Ersatz es haben, any = beim Tausch egal. ascii_bin wie alle festen Werte.
ALTER TABLE fe_device_type_specs
    ADD COLUMN swap_rule VARCHAR(5) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'match' AFTER requires_release,
    ADD CONSTRAINT chk_fe_device_type_specs_swap_rule CHECK (swap_rule IN ('match', 'keep', 'any'));
