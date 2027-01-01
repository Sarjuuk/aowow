![logo](static/images/logos/home.png)


## Build Status
![fuck it ship it](https://raw.githubusercontent.com/andrewsbarbaro/for-the-badge/refs/heads/master/public/featured/featured-fuck-it-ship-it.svg)


## Introduction

AoWoW is a Database tool for World of Warcraft v3.3.5 (build 12340)
It is based upon the other famous Database tool for WoW, featuring the red smiling rocket.
While the first releases can be found as early as 2008, today it is impossible to say who created this project.
This is a complete rewrite of the serverside php code and update to the clientside javascripts from 2008 to something 2013ish.

I myself take no credit for the clientside scripting, design and layout that these php-scripts cater to.
Also, this project is not meant to be used for commercial purposes of any kind!


## Requirements

+ Webserver running PHP ≥ 8.4 including extensions:
  + [SimpleXML](https://www.php.net/manual/en/book.simplexml.php)
  + [GD](https://www.php.net/manual/en/book.image)
  + [MySQL Improved](https://www.php.net/manual/en/book.mysqli.php)
  + [Multibyte String](https://www.php.net/manual/en/book.mbstring.php)
  + [File Information](https://www.php.net/manual/en/book.fileinfo.php)
  + [Internationalization](https://www.php.net/manual/en/book.intl.php)
  + [GNU Multiple Precision](https://www.php.net/manual/en/book.gmp.php) (When using TrinityCore as auth source)
+ MySQL ≥ 5.7.0 OR MariaDB ≥ 10.6.4 OR similar
+ [Composer](https://getcomposer.org/download/)
+ [TDB 335.25101](https://github.com/TrinityCore/TrinityCore/releases/tag/TDB335.25101) including updates up to [TrinityCore/TrinityCore@8300a6d](https://github.com/TrinityCore/TrinityCore/commit/8300a6d8463aa862ae154392558c1f11dc2fce5d) (no other other providers are supported at this time)
+ WIN: php.exe needs to be added to the `PATH` system variable, if it isn't already. 
+ Tools require cmake: Please refer to the individual repositories for detailed information
  + [MPQExtractor](https://github.com/Sarjuuk/MPQExtractor) / [FFmpeg](https://ffmpeg.org/download.html) / (optional: [BLPConverter](https://github.com/Sarjuuk/BLPConverter))
  + WIN users may find it easier to use these alternatives
     + [MPQEditor](http://www.zezula.net/en/mpq/download.html) / [FFmpeg](http://ffmpeg.zeranoe.com/builds/) / (optional: [BLPConverter](https://github.com/PatrickCyr/BLPConverter))

audio processing may require [lame](https://sourceforge.net/projects/lame/files/lame/3.99/) or [vorbis-tools](https://www.xiph.org/downloads/) (which may require libvorbis (which may require libogg))


#### Highly Recommended
+ setting the following configuration values on your TrinityCore server (and running it once) will greatly increase the accuracy of spawn points
  > Calculate.Creature.Zone.Area.Data = 1  
  > Calculate.Gameobject.Zone.Area.Data = 1


## Install

#### 1. Acquire the required repositories
`git clone git@github.com:Sarjuuk/aowow.git aowow`  
`git clone git@github.com:Sarjuuk/MPQExtractor.git MPQExtractor`  

#### 2. Prepare the database  
Ensure that the account you are going to use has **full** access on the database AoWoW is going to occupy and ideally only **read** access on the world and optionally auth and characters databases you are going to reference.  
Import files 01 - 03 from `setup/sql/` in order into the AoWoW database `mysql --default-character-set=utf8 -p {your-db-here} < setup/sql/01-db_structure.sql`, etc.  

**Optional**: If you are using MySQL ≥ 8.4.0 and want to support fulltext search for locale zhCN, additionally import `setup/sql/04-db_optional_mysql_only.sql`. Enables this in settings after AoWoW has been set up.  

#### 3. Server created files
See to it, that the web server is able to write the following directories and their children. If they are missing, the setup will create them with appropriate permissions
 * `cache/`
 * `config/`
 * `static/download/`
 * `static/widgets/`
 * `static/js/`
 * `static/uploads/`
 * `static/images/wow/`
 * `datasets/`  
 
#### 4. Extract the client archives (MPQs)
Extract the following directories from the client archives into `setup/mpqdata/`, while maintaining patch order (named MPQs first -> patch.mpq -> patch-[2 -> 9].mpq -> patch-[A -> Z].mpq). Replace files from previous patches if asked to.  
⚠ DO NOT change the case of the extracted files. (i.e. don't use the `-c` switch when using the MPQExtractor)  
  
   .. for every locale you are going to use:
   > \<localeCode>/DBFilesClient/  
   > \<localeCode>/Interface/WorldMap/  
   > \<localeCode>/Interface/FrameXML/GlobalStrings.lua  
   
   .. once is enough (still apply the localeCode though):
   > \<localeCode>/Interface/TalentFrame/  
   > \<localeCode>/Interface/Icons/  
   > \<localeCode>/Interface/Spellbook/  
   > \<localeCode>/Interface/PaperDoll/  
   > \<localeCode>/Interface/Glues/CharacterCreate/  
   > \<localeCode>/Interface/Pictures  
   > \<localeCode>/Interface/PvPRankBadges  
   > \<localeCode>/Interface/FlavorImages  
   > \<localeCode>/Interface/Calendar/Holidays/  
   > \<localeCode>/Sound/  

#### 5. Reencode the audio files
WAV-files need to be reencoded as `ogg/vorbis` and some MP3s may identify themselves as `application/octet-stream` instead of `audio/mpeg`.  
 * [example for WIN](https://gist.github.com/Sarjuuk/d77b203f7b71d191509afddabad5fc9f)  
 * [example for \*nix](https://gist.github.com/Sarjuuk/1f05ef2affe49a7e7ca0fad7b01c081d)

#### 6. Install dependencies with composer
`php composer.phar install --no-dev` on a project level composer install, or  
`composer install --no-dev` on a system level composer install

#### 7. Run the initial setup from the CLI
`php aowow --setup`.  
This should guide you through with minimal input required from your end, but will take some time though, especially compiling the zone-images. Use it to familiarize yourself with the other functions this setup has. Yes, I'm dead serious: *Go read the code!* It will help you understand how to configure AoWoW and keep it in sync with your world database.  
When you've created your admin account you are done.

#### 8. Optional: 3D model viewer
NPC, object and item pages can show their model in 3D below the Quick Facts, rendered in the browser with WebGL from your own client data. "View in 3D" opens a larger view. The profiler shows the character with its looks and equipment. It is disabled by default.
 * Additionally extract these directories from the client archives into `setup/mpqdata/` (or `setup/mpqdata/<localeCode>/`): `Creature/`, `Character/`, `Item/ObjectComponents/`, `Item/TextureComponents/`, `Textures/BakedNpcTextures/`, `Spells/`, `Particles/`, `Interface/Buttons/` and `Interface/Glues/Models/`. From `World/` only the models and textures are needed, so extract just its `*.m2`, `*.skin` and `*.blp` files (e.g. with the MPQExtractor masks `World\*.m2`, `World\*.skin` and `World\*.blp`). That is under 1 GB, while the terrain (`World/Maps/`) and WMO files in there take about 7 GB and are not used. `Spells/` holds the effect models of weapon glows (item visuals). Their particles and ribbons, and those of many other models, use textures from `Particles/` and, as Blizzard stored them there, from `Interface/Buttons/` (e.g. `GlowStar.blp`) and `Interface/Glues/Models/` (login screen textures such as `UI_MainMenu/FlameLick.blp`). Only the textures in use are converted, not the whole directories.
 * Run `php aowow --build=modelviewer`. It converts the models to compressed `.mvz` files in `static/modelviewer/models/` and their textures to `static/modelviewer/textures2/`. This takes a while and the site stays in maintenance mode until it finishes. Add `--force` to convert everything again. If you extract missing directories later, finish the build first and then run it with `--force`.
   * If the build is interrupted, run the same command again. It goes on where it stopped, with `--force` too. The site then stays in maintenance mode until you set `MAINTENANCE` back to 0 via `php aowow --configure`.
   * It can be split into `--npc-models`, `--object-models`, `--character-models` and `--item-models`, e.g. `php aowow --build=modelviewer --item-models`. Run all four at least once.
   * After an update of AoWoW it converts the models again if their file format changed. Without a finished build after that some effects can be missing. Model files from before the `.mvz` format (`.json`) are deleted. Clear the page cache after such an update, as cached pages can still lack scripts the viewer needs.
 * Enable `MODELVIEWER_3D` via `php aowow --configure`. Clear the page cache afterwards, as cached pages keep their old state until they expire.

To serve the model files from another host, copy both directories there and set `MODELVIEWER_URL` to the directory containing `models/` and `textures2/`. Without it they are loaded from `STATIC_URL/modelviewer/`. Whenever that host differs from your AoWoW site, it must send an `Access-Control-Allow-Origin` header for your site, as WebGL refuses cross-origin textures otherwise. It must serve the `.mvz` files as they are, without a `Content-Encoding` header, as the viewer decompresses them itself. With `MODELVIEWER_URL` set AoWoW can't check beforehand whether a model exists, so "View in 3D" may also be offered where the viewer then reports that no model is available.

Models play their most common idle animation in a loop. NPCs are shown with their armor and the weapons from `creature_equip_template`, held or put away depending on their `SheathState`. Weapons, shields, helmets and shoulders are shown on their own (helmets on the human male variant). Other armor is shown worn by a character, with a race and gender picker. The glow of a weapon (its item visual) is shown everywhere the weapon is, in the profiler the one of its enchantment replaces it. Temporary enchantments, rotating textures, particles along a path and guild emblems on tabards are not shown and WMO based gameobjects (large buildings, ships) are not converted.


## Troubleshooting

See [Wiki - FAQ](https://github.com/Sarjuuk/aowow/wiki/faq).


## Thanks

@mix: for providing the php-script to parse .blp and .dbc into usable images and tables  
@LordJZ: the wrapper-class for DBSimple; the basic idea for the user-class  
@kliver: basic implementation of screenshot uploads  
@Sarjuuk: maintainer of the project  
[pako](https://github.com/nodeca/pako): zlib for JavaScript, unpacks the files of the 3D model viewer  


## Special Thanks
Said website with the red smiling rocket, for providing this beautiful website!
Please do not regard this project as blatant rip-off, rather as "We do really liked your presentation, but since time and content progresses, you are sadly no longer supplying the data we need".

![uses badges](https://raw.githubusercontent.com/andrewsbarbaro/for-the-badge/refs/heads/master/public/featured/featured-uses-badges.svg)
