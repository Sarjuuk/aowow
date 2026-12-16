<?php

namespace Aowow;

if (!defined('AOWOW_REVISION'))
    die('illegal access');


class EventScriptCommand
{
    use TrEventHelper;

    public const int TALK                 = 0;              // Creature say/whisper/yell/textemote.
    public const int EMOTE                = 1;              // Play emote on creature.
    public const int FIELD_SET            = 2;              // Change the value at an index for the player.
    public const int MOVE_TO              = 3;              // Relocate creature to a destination.
    public const int FLAG_SET             = 4;              // Turns on bits on a flag field at an index for the player.
    public const int FLAG_REMOVE          = 5;              // Turns off bits on a flag field at an index for the player.
    public const int TELEPORT_TO          = 6;              // Teleports the player to a location.
    public const int QUEST_EXPLORED       = 7;              // Satisfies the explore requirement for a quest.
    public const int KILL_CREDIT          = 8;              // Gives kill credit to the player.
    public const int RESPAWN_GAMEOBJECT   = 9;              // Spawns a despawned gameobject.
    public const int TEMP_SUMMON_CREATURE = 10;             // Temporarily summons a creature.
    public const int OPEN_DOOR            = 11;             // Opens a door gameobject (type 0).
    public const int CLOSE_DOOR           = 12;             // Closes a door gameobject (type 0).
    public const int ACTIVATE_OBJECT      = 13;             // Activates an object.
    public const int REMOVE_AURA          = 14;             // Removes an aura due to a spell.
    public const int CAST_SPELL           = 15;             // Casts a spell.
    public const int PLAY_SOUND           = 16;             // Plays a sound.
    public const int CREATE_ITEM          = 17;             // Creates specified amount of items for the player.
    public const int DESPAWN_SELF         = 18;             // Forces unit to despawn.
    public const int LOAD_PATH            = 20;             // Load path to unit, then unit starts waypoint movement.
    public const int CALLSCRIPT_TO_UNIT   = 21;             // Calls script from one of \*_scripts table with given unit as source.
    public const int KILL                 = 22;             // Changes state of the creature to dead and optionally removes its corpse.
    public const int ORIENTATION          = 30;             // Changes unit's orientation (Used in Waypoint Scripts)
    public const int EQUIP                = 31;             // Sets creature equipment.
    public const int MODEL                = 32;             // Sets creature model.
    public const int CLOSE_GOSSIP         = 33;             // Closes gossip window. This command is only used for Gossip Scripts.
    public const int PLAYMOVIE            = 34;             // Plays movie.
    public const int MOVEMENT             = 35;             // Updates creature movement.
    public const int PLAY_ANIMKIT         = 36;             // (NOT ON 3.3.5A, DON'T REUSE)

    private const string TOOLTIP_TPL = '[tooltip name=cmd-#rowIdx#]%1$s[/tooltip][span tooltip=cmd-#rowIdx#]%2$s[/span]';

    /**
     * Event parameter definitions.
     *
     * The first five values define the event parameters. Each value is either
     * a positive integer type or an array containing a validation function,
     * parameter index, and extra parameter. The sixth value is the error class.
     *
     * @var array<int, array<int|array{0: string, 1: int, 2: bool}|null>>
     */
    private array $data = array(                            // [datalong1, datalong2, dataint, WorldPos]
        self::TALK                 => [true, true, true, null], // ChatType, TalkSource, BroadcastTextId, null
        self::EMOTE                => [Type::EMOTE, true, null, null], // EmoteId, IsState, null, null
        self::FIELD_SET            => [true, true, null, null], // FieldIdx, Value, null, null
        self::MOVE_TO              => [null, ['formatTime', 10, true], null, true], // null, seconds, null, Destination
        self::FLAG_SET             => [true, true, null, null], // FieldIdx, Value, null, null
        self::FLAG_REMOVE          => [true, true, null, null], // FieldIdx, Value, null, null
        self::TELEPORT_TO          => [true, true, null, true], // MapId, IsCreatureTarget, null, Destination
        self::QUEST_EXPLORED       => [Type::QUEST, true, null, null], // QuestId, Distance, null, null
        self::KILL_CREDIT          => [Type::NPC, true, null, null], // NpcId, IsPartyCredit, null, null
        self::RESPAWN_GAMEOBJECT   => [true, ['formatTime', 11, false], null, null], // ObjectGuid, DespawnSeconds, null, null
        self::TEMP_SUMMON_CREATURE => [Type::NPC, ['formatTime', 11, true], null, true], // NpcId, DespawnSeconds, null, Destination
        self::OPEN_DOOR            => [true, ['formatTime', 10, true], null, null], // ObjectGuid, ResetSeconds, null, null
        self::CLOSE_DOOR           => [true, ['formatTime', 10, true], null, null], // ObjectGuid, ResetSeconds, null, null
        self::ACTIVATE_OBJECT      => [null, null, null, null], // null, null, null, null
        self::REMOVE_AURA          => [Type::SPELL, true, null, null], // SpellId, Target, null, null
        self::CAST_SPELL           => [Type::SPELL, true, true, null], // SpellId, CasterRelation, IsTriggeredOrNpcId, null
        self::PLAY_SOUND           => [Type::SOUND, true, null, null], // SoundId, PlayFlags, null, null
        self::CREATE_ITEM          => [Type::ITEM, true, null, null], // ItemId, Amount, null, null
        self::DESPAWN_SELF         => [['formatTime', 10, true], null, null, null], // DespawnSeconds, null, null, null
        self::LOAD_PATH            => [true, true, null, null], // PathId, IsRepeating, null, null
        self::CALLSCRIPT_TO_UNIT   => [Type::NPC, true, true, null], // NpcGuid, ScriptId, ScriptType, null
        self::KILL                 => [null, null, true, null], // null, null, DoRemoveCorpse, null
        self::ORIENTATION          => [true, null, null, true], // Facing, null, null, Orientation
        self::EQUIP                => [true, null, null, null], // CreatureEquipTemplate, null, null, null
        self::MODEL                => [true, null, null, null], // CreatureDisplayInfoId, null, null, null
        self::CLOSE_GOSSIP         => [null, null, null, null], // null, null, null, null
        self::PLAYMOVIE            => [true, null, null, null], // MovieId, null, null, null
        self::MOVEMENT             => [true, true, true, null]  // MotionType, MotionDistance, PathId, null
    );

    private array $jsGlobals  = [];

    public function __construct(
        public  readonly     int    $cmd,
        public  private(set) array  $param,
        public  readonly     array  $worldPos,
        private EventScript        &$eventScript)
    {
        // init additional parameters
        $this->param = array_pad($this->param, 16, '');
    }

    public function process() : array
    {
        $cmd    =
        $footer = '';

        $commandTT = Lang::eventScript('commandTT', [$this->cmd, ...array_slice($this->param, 0, 3), ...$this->worldPos]);
        $cParams   = $this->data[$this->cmd];

        for ($i = 0; $i < 4; $i++)
        {
            if (is_array($cParams[$i]))
            {
                [$fn, $idx, $extraParam] = $cParams[$i];

                $this->param[$idx] = $this->{$fn}($this->param[$i], $this->param[$i + 1], $extraParam);
            }
            else if (is_int($cParams[$i]) && $this->param[$i])
                $this->jsGlobals[$cParams[$i]][$this->param[$i]] = $this->param[$i];
        }

        // non-generic cases
        switch ($this->cmd)
        {
            case self::TALK:
                $this->param[10] = Lang::npc('textTypes');
                break;
            case self::EMOTE:

                break;
            case self::FIELD_SET:

                break;
            case self::MOVE_TO:

                break;
            case self::FLAG_SET:
            case self::FLAG_REMOVE:

                break;
            case self::TELEPORT_TO:

                break;
            case self::QUEST_EXPLORED:

                break;
            case self::KILL_CREDIT:

                break;
            case self::RESPAWN_GAMEOBJECT:
                if ($_ = $this->resolveGuid(Type::OBJECT, $this->param[0]))
                {
                    $this->param[10] = $_;
                    $this->jsGlobals[Type::OBJECT][$_] = $_;
                }
                else
                    $this->param[10] = Lang::smartAI('entityUNK');

                break;
            case self::TEMP_SUMMON_CREATURE:
                [$x, $y, $z, $o] = $this->worldPos;
                $this->param[15] = Lang::smartAI('targets', SmartTarget::TARGET_POSITION);

                if (($map = $this->eventScript->mapId) !== null)
                {
                    if ($pos = WorldPosition::toZonePos($map, $x, $y, $this->eventScript->areaId, $this->eventScript->floor))
                    {
                        $this->param[13] = $pos[0]['areaId'];
                        $this->param[14] = ' floor=2 pins='.sprintf('%03d%03d', $pos[0]['posX'] * 10, $pos[0]['posY'] * 10);
                        if ($pos[0]['floor'])
                            $this->param[14] .= ' floor='.$pos[0]['floor'];
                    }
                    // maybe the mapId is an instane map
                    else if ($area = DB::Aowow()->selectRow('SELECT `id`, `name_loc0`, name_loc%i FROM ::zones WHERE `mapId` = %i', Lang::getLocale()->value, $map))
                    {
                        $this->param[13] = $area['id'];
                        $this->param[15] = Util::localizedString($area, 'name');
                    }
                }

                break;
            case self::OPEN_DOOR:
            case self::CLOSE_DOOR:

                break;
            case self::ACTIVATE_OBJECT:

                break;
            case self::REMOVE_AURA:

                break;
            case self::CAST_SPELL:
                // if castRelation < 4
                //     triggered = Flags & 1
                // else
                //     triggered = Flags < 0

                break;
            case self::PLAY_SOUND:

                break;
            case self::CREATE_ITEM:

                break;
            case self::DESPAWN_SELF:

                break;
            case self::LOAD_PATH:

                break;
            case self::CALLSCRIPT_TO_UNIT:

                break;
            case self::KILL:

                break;
            case self::ORIENTATION:

                break;
            case self::EQUIP:

                break;
            case self::MODEL:

                break;
            case self::CLOSE_GOSSIP:

                break;
            case self::PLAYMOVIE:

                break;
            case self::MOVEMENT:

                break;

            case self::TARGET_HOSTILE_SECOND_AGGRO:
            case self::TARGET_HOSTILE_LAST_AGGRO:
            case self::TARGET_HOSTILE_RANDOM:
            case self::TARGET_HOSTILE_RANDOM_NOT_TOP:
                if ($this->param[2])
                    $this->param[10] = Lang::spell('powerTypes', $this->param[2] - 1);
                break;
            case self::TARGET_VEHICLE_PASSENGER:
                if ($this->param[0])
                    $this->param[10] = Lang::concat(Util::mask2bits($this->param[0]));
                break;
            case self::TARGET_CREATURE_GUID:
                if ($_ = $this->resolveGuid(Type::NPC, $this->param[0]))
                {
                    $this->jsGlobals[Type::NPC][$_] = $_;
                    $this->param[10] = $_;
                }
                break;
            case self::TARGET_GAMEOBJECT_GUID:
                if ($_ = $this->resolveGuid(Type::OBJECT, $this->param[0]))
                {
                    $this->jsGlobals[Type::OBJECT][$_] = $_;
                    $this->param[10] = $_;
                }
                break;
        }

        $this->eventScript->addJsGlobals($this->jsGlobals);

        $cmd = Lang::eventScript('commands', $this->cmd, 0, $this->param) ?? Lang::eventScript('commandUNK', [$this->cmd]);
        if ($footer)
            $footer = Lang::eventScript('commands', $this->cmd, 1, (array)$footer);

        // resolve conditionals
        $cmd = preg_replace_callback(self::CONDITIONAL_PATTERN, fn($m) => $m[1] ? $m[2] : $m[3], $cmd);

        $cmd = self::unescapeForConditional($cmd);

        // wrap in tooltip
        return [sprintf(self::TOOLTIP_TPL, $commandTT, $cmd), $footer];
    }

    public function getWorldPos() : array
    {
        return $this->worldPos;
    }
}

?>
