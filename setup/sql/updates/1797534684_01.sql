-- hidden cloaks of synced characters were stored at SLOT_BACK (14), the profiler reads them at position 3 of its slot list
UPDATE `aowow_profiler_profiles` SET `nomodelMask` = (`nomodelMask` & ~(1 << 14)) | (1 << 3) WHERE `custom` = 0 AND `nomodelMask` & (1 << 14);
