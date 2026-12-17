-- hidden cloaks of synced characters were stored at SLOT_BACK (14), the profiler reads them at position 3 of its slot list. 14 is a trinket there and can't be set by hand, so copies in custom profiles are fixed too
UPDATE `aowow_profiler_profiles` SET `nomodelMask` = (`nomodelMask` & ~(1 << 14)) | (1 << 3) WHERE `nomodelMask` & (1 << 14);
