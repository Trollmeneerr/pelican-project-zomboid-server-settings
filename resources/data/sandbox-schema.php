<?php

// Generated from ZomboidConfigService v2.2.9. Plain data, loaded once by Defaults.

return array (
  'zombies' => 
  array (
    'label' => 'Population & Zombies',
    'fields' => 
    array (
      0 => 
      array (
        'key' => 'Zombies',
        'label' => 'Zombie Count',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Insane',
          2 => '2 - Very High',
          3 => '3 - High',
          4 => '4 - Normal',
          5 => '5 - Low',
          6 => '6 - None',
        ),
      ),
      1 => 
      array (
        'key' => 'Distribution',
        'label' => 'Zombie Distribution',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Urban Focused',
          2 => '2 - Uniform',
        ),
      ),
      2 => 
      array (
        'key' => 'ZombieVoronoiNoise',
        'label' => 'Voronoi Noise Distribution (B42)',
        'type' => 'bool',
      ),
      3 => 
      array (
        'key' => 'ZombieRespawn',
        'label' => 'Zombie Respawn Preset',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - High',
          2 => '2 - Normal',
          3 => '3 - Low',
          4 => '4 - None',
        ),
      ),
      4 => 
      array (
        'key' => 'ZombieMigrate',
        'label' => 'Zombie Cell Migration',
        'type' => 'bool',
      ),
      5 => 
      array (
        'key' => 'MultiHitZombies',
        'label' => 'Weapon Multi-Hit',
        'type' => 'bool',
      ),
      6 => 
      array (
        'key' => 'RearVulnerability',
        'label' => 'Rear Vulnerability',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Low',
          2 => '2 - Medium',
          3 => '3 - High',
        ),
      ),
      7 => 
      array (
        'key' => 'AttackBlockMovements',
        'label' => 'Melee Movement Disruption',
        'type' => 'bool',
      ),
      8 => 
      array (
        'key' => 'ZombieConfig.PopulationMultiplier',
        'label' => 'Population Multiplier',
        'type' => 'float',
        'step' => '0.05',
      ),
      9 => 
      array (
        'key' => 'ZombieConfig.PopulationStartMultiplier',
        'label' => 'Start Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      10 => 
      array (
        'key' => 'ZombieConfig.PopulationPeakMultiplier',
        'label' => 'Peak Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      11 => 
      array (
        'key' => 'ZombieConfig.PopulationPeakDay',
        'label' => 'Population Peak Day',
        'type' => 'int',
      ),
      12 => 
      array (
        'key' => 'ZombieConfig.RespawnHours',
        'label' => 'Respawn Hours (0 = Off)',
        'type' => 'float',
        'step' => '1',
      ),
      13 => 
      array (
        'key' => 'ZombieConfig.RespawnUnseenHours',
        'label' => 'Respawn Unseen Hours',
        'type' => 'float',
        'step' => '1',
      ),
      14 => 
      array (
        'key' => 'ZombieConfig.RespawnMultiplier',
        'label' => 'Respawn Multiplier',
        'type' => 'float',
        'step' => '0.05',
      ),
      15 => 
      array (
        'key' => 'ZombieConfig.RedistributeHours',
        'label' => 'Redistribute Hours',
        'type' => 'float',
        'step' => '1',
      ),
      16 => 
      array (
        'key' => 'ZombieConfig.FollowSoundDistance',
        'label' => 'Follow Sound Distance',
        'type' => 'int',
      ),
      17 => 
      array (
        'key' => 'ZombieConfig.RallyGroupSize',
        'label' => 'Rally Group Size (0 = Off)',
        'type' => 'int',
      ),
      18 => 
      array (
        'key' => 'ZombieConfig.ZombiesCountBeforeDelete',
        'label' => 'Max Tracked Zombies Before Cleanup',
        'type' => 'int',
      ),
    ),
  ),
  'lore' => 
  array (
    'label' => 'Zombie Lore',
    'fields' => 
    array (
      0 => 
      array (
        'key' => 'ZombieLore.Speed',
        'label' => 'Speed',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Sprinters',
          2 => '2 - Fast Shamblers',
          3 => '3 - Shamblers',
          4 => '4 - Random',
        ),
      ),
      1 => 
      array (
        'key' => 'ZombieLore.SprinterPercentage',
        'label' => 'Sprinter Percentage (if Random)',
        'type' => 'int',
      ),
      2 => 
      array (
        'key' => 'ZombieLore.Strength',
        'label' => 'Strength',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Superhuman',
          2 => '2 - Normal',
          3 => '3 - Weak',
          4 => '4 - Random',
        ),
      ),
      3 => 
      array (
        'key' => 'ZombieLore.Toughness',
        'label' => 'Toughness',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Tough',
          2 => '2 - Normal',
          3 => '3 - Fragile',
          4 => '4 - Random',
        ),
      ),
      4 => 
      array (
        'key' => 'ZombieLore.Transmission',
        'label' => 'Transmission',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Blood + Saliva',
          2 => '2 - Saliva Only',
          3 => '3 - Everyone\'s Infected',
          4 => '4 - None',
        ),
      ),
      5 => 
      array (
        'key' => 'ZombieLore.Mortality',
        'label' => 'Infection Mortality',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Instant',
          2 => '2 - 0-30 Seconds',
          3 => '3 - 0-1 Minutes',
          4 => '4 - 0-12 Hours',
          5 => '5 - 2-3 Days',
          6 => '6 - 1-2 Weeks',
          7 => '7 - Never',
        ),
      ),
      6 => 
      array (
        'key' => 'ZombieLore.Reanimate',
        'label' => 'Reanimate Time',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Instant',
          2 => '2 - 0-30 Seconds',
          3 => '3 - 0-1 Minutes',
          4 => '4 - 0-12 Hours',
          5 => '5 - 2-3 Days',
          6 => '6 - 1-2 Weeks',
        ),
      ),
      7 => 
      array (
        'key' => 'ZombieLore.Cognition',
        'label' => 'Cognition',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Navigate + Use Doors',
          2 => '2 - Navigate',
          3 => '3 - Basic Navigation',
          4 => '4 - Random',
        ),
      ),
      8 => 
      array (
        'key' => 'ZombieLore.DoorOpeningPercentage',
        'label' => 'Door Opening Percentage',
        'type' => 'int',
      ),
      9 => 
      array (
        'key' => 'ZombieLore.CrawlUnderVehicle',
        'label' => 'Crawl Under Vehicles',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Crawlers Only',
          2 => '2 - Extremely Rare',
          3 => '3 - Rare',
          4 => '4 - Sometimes',
          5 => '5 - Often',
          6 => '6 - Very Often',
          7 => '7 - Always',
        ),
      ),
      10 => 
      array (
        'key' => 'ZombieLore.Memory',
        'label' => 'Memory',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Long',
          2 => '2 - Normal',
          3 => '3 - Short',
          4 => '4 - None',
          5 => '5 - Random',
          6 => '6 - Random (Normal/None)',
        ),
      ),
      11 => 
      array (
        'key' => 'ZombieLore.Sight',
        'label' => 'Sight',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Eagle',
          2 => '2 - Normal',
          3 => '3 - Poor',
          4 => '4 - Random',
          5 => '5 - Random (Normal/Poor)',
        ),
      ),
      12 => 
      array (
        'key' => 'ZombieLore.Hearing',
        'label' => 'Hearing',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Pinpoint',
          2 => '2 - Normal',
          3 => '3 - Poor',
          4 => '4 - Random',
          5 => '5 - Random (Normal/Poor)',
        ),
      ),
      13 => 
      array (
        'key' => 'ZombieLore.SpottedLogic',
        'label' => 'B42 Stealth / Spotted Logic',
        'type' => 'bool',
      ),
      14 => 
      array (
        'key' => 'ZombieLore.ActiveOnly',
        'label' => 'Day/Night Active',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Both',
          2 => '2 - Night',
          3 => '3 - Day',
        ),
      ),
      15 => 
      array (
        'key' => 'ZombieLore.ThumpNoChasing',
        'label' => 'Environmental Attacks',
        'type' => 'bool',
      ),
      16 => 
      array (
        'key' => 'ZombieLore.ThumpOnConstruction',
        'label' => 'Damage Construction',
        'type' => 'bool',
      ),
      17 => 
      array (
        'key' => 'ZombieLore.TriggerHouseAlarm',
        'label' => 'Trigger House Alarms',
        'type' => 'bool',
      ),
      18 => 
      array (
        'key' => 'ZombieLore.ZombiesDragDown',
        'label' => 'Drag Down',
        'type' => 'bool',
      ),
      19 => 
      array (
        'key' => 'ZombieLore.ZombiesCrawlersDragDown',
        'label' => 'Crawlers Contribute to Drag Down',
        'type' => 'bool',
      ),
      20 => 
      array (
        'key' => 'ZombieLore.ZombiesFenceLunge',
        'label' => 'Fence Lunge',
        'type' => 'bool',
      ),
      21 => 
      array (
        'key' => 'ZombieLore.FenceThumpersRequired',
        'label' => 'Zombies Needed to Break Tall Fence',
        'type' => 'int',
      ),
    ),
  ),
  'world' => 
  array (
    'label' => 'Time, World & Map',
    'fields' => 
    array (
      0 => 
      array (
        'key' => 'DayLength',
        'label' => 'Day Length',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - 15 Minutes',
          2 => '2 - 30 Minutes',
          3 => '3 - 1 Hour',
          4 => '4 - 1 Hour, 30 Minutes',
          5 => '5 - 2 Hours',
          6 => '6 - 3 Hours',
          7 => '7 - 4 Hours',
          8 => '8 - 5 Hours',
          9 => '9 - 6 Hours',
          10 => '10 - 7 Hours',
          11 => '11 - 8 Hours',
          12 => '12 - 9 Hours',
          13 => '13 - 10 Hours',
          14 => '14 - 11 Hours',
          15 => '15 - 12 Hours',
          16 => '16 - 13 Hours',
          17 => '17 - 14 Hours',
          18 => '18 - 15 Hours',
          19 => '19 - 16 Hours',
          20 => '20 - 17 Hours',
          21 => '21 - 18 Hours',
          22 => '22 - 19 Hours',
          23 => '23 - 20 Hours',
          24 => '24 - 21 Hours',
          25 => '25 - 22 Hours',
          26 => '26 - 23 Hours',
          27 => '27 - Real-time',
        ),
      ),
      1 => 
      array (
        'key' => 'StartMonth',
        'label' => 'Start Month (1-12)',
        'type' => 'int',
      ),
      2 => 
      array (
        'key' => 'StartDay',
        'label' => 'Start Day (1-31)',
        'type' => 'int',
      ),
      3 => 
      array (
        'key' => 'StartTime',
        'label' => 'Start Time',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - 7 AM',
          2 => '2 - 9 AM',
          3 => '3 - 12 PM',
          4 => '4 - 2 PM',
          5 => '5 - 5 PM',
          6 => '6 - 9 PM',
          7 => '7 - 12 AM',
          8 => '8 - 2 AM',
          9 => '9 - 5 AM',
        ),
      ),
      4 => 
      array (
        'key' => 'WaterShut',
        'label' => 'Water Shutoff',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Instant',
          2 => '2 - 0-30 Days',
          3 => '3 - 0-2 Months',
          4 => '4 - 0-6 Months',
          5 => '5 - 0-1 Year',
          6 => '6 - 0-5 Years',
          7 => '7 - 2-6 Months',
          8 => '8 - 6-12 Months',
          9 => '9 - Disabled',
        ),
      ),
      5 => 
      array (
        'key' => 'ElecShut',
        'label' => 'Electricity Shutoff',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Instant',
          2 => '2 - 0-30 Days',
          3 => '3 - 0-2 Months',
          4 => '4 - 0-6 Months',
          5 => '5 - 0-1 Year',
          6 => '6 - 0-5 Years',
          7 => '7 - 2-6 Months',
          8 => '8 - 6-12 Months',
          9 => '9 - Disabled',
        ),
      ),
      6 => 
      array (
        'key' => 'WaterShutModifier',
        'label' => 'Water Shutoff Modifier (Days)',
        'type' => 'int',
      ),
      7 => 
      array (
        'key' => 'ElecShutModifier',
        'label' => 'Electricity Shutoff Modifier (Days)',
        'type' => 'int',
      ),
      8 => 
      array (
        'key' => 'AlarmDecayModifier',
        'label' => 'Alarm Battery Decay (Days)',
        'type' => 'int',
      ),
      9 => 
      array (
        'key' => 'Helicopter',
        'label' => 'Helicopter Event',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Never',
          2 => '2 - Once',
          3 => '3 - Sometimes',
          4 => '4 - Often',
        ),
      ),
      10 => 
      array (
        'key' => 'MetaEvent',
        'label' => 'Meta Events',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Never',
          2 => '2 - Sometimes',
          3 => '3 - Often',
        ),
      ),
      11 => 
      array (
        'key' => 'GeneratorSpawning',
        'label' => 'Generator Spawn Rate',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Never',
          2 => '2 - Extremely Rare',
          3 => '3 - Rare',
          4 => '4 - Sometimes',
          5 => '5 - Often',
          6 => '6 - Very Often',
          7 => '7 - Always',
        ),
      ),
      12 => 
      array (
        'key' => 'GeneratorFuelConsumption',
        'label' => 'Generator Fuel Consumption',
        'type' => 'float',
        'step' => '0.05',
      ),
      13 => 
      array (
        'key' => 'GeneratorTileRange',
        'label' => 'Generator Tile Range (B42)',
        'type' => 'int',
      ),
      14 => 
      array (
        'key' => 'GeneratorVerticalPowerRange',
        'label' => 'Generator Vertical Floors (B42)',
        'type' => 'int',
      ),
      15 => 
      array (
        'key' => 'AllowExteriorGenerator',
        'label' => 'Allow Exterior Generator',
        'type' => 'bool',
      ),
      16 => 
      array (
        'key' => 'FireSpread',
        'label' => 'Fire Spread',
        'type' => 'bool',
      ),
      17 => 
      array (
        'key' => 'HoursForCorpseRemoval',
        'label' => 'Hours for Corpse Removal',
        'type' => 'float',
        'step' => '1',
      ),
      18 => 
      array (
        'key' => 'LightBulbLifespan',
        'label' => 'Light Bulb Lifespan (B42)',
        'type' => 'float',
        'step' => '0.1',
      ),
      19 => 
      array (
        'key' => 'Basement.SpawnFrequency',
        'label' => 'Basement Spawn Frequency (B42)',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Never',
          2 => '2 - Extremely Rare',
          3 => '3 - Rare',
          4 => '4 - Sometimes',
          5 => '5 - Often',
          6 => '6 - Very Often',
          7 => '7 - Always',
        ),
      ),
      20 => 
      array (
        'key' => 'Map.AllowMiniMap',
        'label' => 'Allow Mini-Map',
        'type' => 'bool',
      ),
      21 => 
      array (
        'key' => 'Map.AllowWorldMap',
        'label' => 'Allow World Map',
        'type' => 'bool',
      ),
      22 => 
      array (
        'key' => 'Map.MapAllKnown',
        'label' => 'Map All Known on Start',
        'type' => 'bool',
      ),
      23 => 
      array (
        'key' => 'Map.MapNeedsLight',
        'label' => 'Reading Map Needs Light (B42)',
        'type' => 'bool',
      ),
    ),
  ),
  'loot' => 
  array (
    'label' => 'Loot Multipliers (B42)',
    'fields' => 
    array (
      0 => 
      array (
        'key' => 'HoursForLootRespawn',
        'label' => 'Hours For Loot Respawn (0 = Off)',
        'type' => 'int',
      ),
      1 => 
      array (
        'key' => 'SeenHoursPreventLootRespawn',
        'label' => 'Seen Hours Prevent Respawn',
        'type' => 'int',
      ),
      2 => 
      array (
        'key' => 'ZombiePopLootEffect',
        'label' => 'Zombie Pop Loot Boost (0-20)',
        'type' => 'int',
      ),
      3 => 
      array (
        'key' => 'FoodLootNew',
        'label' => 'Fresh Food Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      4 => 
      array (
        'key' => 'CannedFoodLootNew',
        'label' => 'Canned Food Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      5 => 
      array (
        'key' => 'WeaponLootNew',
        'label' => 'Melee Weapons Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      6 => 
      array (
        'key' => 'RangedWeaponLootNew',
        'label' => 'Ranged Weapons Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      7 => 
      array (
        'key' => 'AmmoLootNew',
        'label' => 'Ammunition Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      8 => 
      array (
        'key' => 'MedicalLootNew',
        'label' => 'Medical Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      9 => 
      array (
        'key' => 'SurvivalGearsLootNew',
        'label' => 'Survival Gear Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      10 => 
      array (
        'key' => 'MechanicsLootNew',
        'label' => 'Mechanics Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      11 => 
      array (
        'key' => 'LiteratureLootNew',
        'label' => 'Literature Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      12 => 
      array (
        'key' => 'SkillBookLoot',
        'label' => 'Skill Books Multiplier (B42)',
        'type' => 'float',
        'step' => '0.1',
      ),
      13 => 
      array (
        'key' => 'RecipeResourceLoot',
        'label' => 'Recipe Magazines Multiplier (B42)',
        'type' => 'float',
        'step' => '0.1',
      ),
      14 => 
      array (
        'key' => 'MediaLootNew',
        'label' => 'VHS / CDs Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      15 => 
      array (
        'key' => 'MaterialLootNew',
        'label' => 'Crafting Materials Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      16 => 
      array (
        'key' => 'ToolLootNew',
        'label' => 'Tools Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      17 => 
      array (
        'key' => 'FarmingLootNew',
        'label' => 'Farming & Seeds Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      18 => 
      array (
        'key' => 'ClothingLootNew',
        'label' => 'Clothing Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      19 => 
      array (
        'key' => 'ContainerLootNew',
        'label' => 'Bags & Containers Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      20 => 
      array (
        'key' => 'KeyLootNew',
        'label' => 'Keys & Key Rings Multiplier (B42)',
        'type' => 'float',
        'step' => '0.1',
      ),
      21 => 
      array (
        'key' => 'CookwareLootNew',
        'label' => 'Cookware Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      22 => 
      array (
        'key' => 'MementoLootNew',
        'label' => 'Mementos Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      23 => 
      array (
        'key' => 'OtherLootNew',
        'label' => 'Other Loot Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
    ),
  ),
  'animals' => 
  array (
    'label' => 'Animals & Farming (B42)',
    'fields' => 
    array (
      0 => 
      array (
        'key' => 'AnimalStatsModifier',
        'label' => 'Animal Stats Modifier',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Ultra Fast',
          2 => '2 - Very Fast',
          3 => '3 - Fast',
          4 => '4 - Normal',
          5 => '5 - Slow',
          6 => '6 - Very Slow',
        ),
      ),
      1 => 
      array (
        'key' => 'AnimalMetaStatsModifier',
        'label' => 'Animal Meta Stats Modifier',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Ultra Fast',
          2 => '2 - Very Fast',
          3 => '3 - Fast',
          4 => '4 - Normal',
          5 => '5 - Slow',
          6 => '6 - Very Slow',
        ),
      ),
      2 => 
      array (
        'key' => 'AnimalPregnancyTime',
        'label' => 'Pregnancy Duration',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Ultra Fast',
          2 => '2 - Very Fast',
          3 => '3 - Fast',
          4 => '4 - Normal',
          5 => '5 - Slow',
          6 => '6 - Very Slow',
        ),
      ),
      3 => 
      array (
        'key' => 'AnimalAgeModifier',
        'label' => 'Animal Aging Speed',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Ultra Fast',
          2 => '2 - Very Fast',
          3 => '3 - Fast',
          4 => '4 - Normal',
          5 => '5 - Slow',
          6 => '6 - Very Slow',
        ),
      ),
      4 => 
      array (
        'key' => 'AnimalMilkIncModifier',
        'label' => 'Milk Production Rate',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Ultra Fast',
          2 => '2 - Very Fast',
          3 => '3 - Fast',
          4 => '4 - Normal',
          5 => '5 - Slow',
          6 => '6 - Very Slow',
        ),
      ),
      5 => 
      array (
        'key' => 'AnimalWoolIncModifier',
        'label' => 'Wool Growth Rate',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Ultra Fast',
          2 => '2 - Very Fast',
          3 => '3 - Fast',
          4 => '4 - Normal',
          5 => '5 - Slow',
          6 => '6 - Very Slow',
        ),
      ),
      6 => 
      array (
        'key' => 'AnimalRanchChance',
        'label' => 'Animal Ranch Spawn Chance',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Never',
          2 => '2 - Extremely Rare',
          3 => '3 - Rare',
          4 => '4 - Sometimes',
          5 => '5 - Often',
          6 => '6 - Very Often',
          7 => '7 - Always',
        ),
      ),
      7 => 
      array (
        'key' => 'AnimalEggHatch',
        'label' => 'Egg Hatch Speed',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Ultra Fast',
          2 => '2 - Very Fast',
          3 => '3 - Fast',
          4 => '4 - Normal',
          5 => '5 - Slow',
          6 => '6 - Very Slow',
        ),
      ),
      8 => 
      array (
        'key' => 'AnimalGrassRegrowTime',
        'label' => 'Grass Regrow Hours',
        'type' => 'int',
      ),
      9 => 
      array (
        'key' => 'AnimalMetaPredator',
        'label' => 'Meta Predators Attack Livestock',
        'type' => 'bool',
      ),
      10 => 
      array (
        'key' => 'AnimalMatingSeason',
        'label' => 'Seasonal Mating',
        'type' => 'bool',
      ),
      11 => 
      array (
        'key' => 'AnimalSoundAttractZombies',
        'label' => 'Animal Sounds Attract Zombies',
        'type' => 'bool',
      ),
      12 => 
      array (
        'key' => 'FarmingSpeedNew',
        'label' => 'Crop Growth Speed Multiplier (B42)',
        'type' => 'float',
        'step' => '0.1',
      ),
      13 => 
      array (
        'key' => 'FarmingAmountNew',
        'label' => 'Crop Harvest Yield Multiplier (B42)',
        'type' => 'float',
        'step' => '0.1',
      ),
      14 => 
      array (
        'key' => 'PlantGrowingSeasons',
        'label' => 'Seasonal Crop Growing',
        'type' => 'bool',
      ),
      15 => 
      array (
        'key' => 'KillInsideCrops',
        'label' => 'Indoor Crops Die',
        'type' => 'bool',
      ),
    ),
  ),
  'character' => 
  array (
    'label' => 'Character, Strain & XP',
    'fields' => 
    array (
      0 => 
      array (
        'key' => 'StarterKit',
        'label' => 'Spawn With Starter Kit',
        'type' => 'bool',
      ),
      1 => 
      array (
        'key' => 'CharacterFreePoints',
        'label' => 'Free Trait Points',
        'type' => 'int',
      ),
      2 => 
      array (
        'key' => 'MinutesPerPage',
        'label' => 'Minutes Per Skill Book Page',
        'type' => 'float',
        'step' => '0.05',
      ),
      3 => 
      array (
        'key' => 'LevelForMediaXPCutoff',
        'label' => 'VHS/TV Media XP Level Cutoff',
        'type' => 'int',
      ),
      4 => 
      array (
        'key' => 'LevelForDismantleXPCutoff',
        'label' => 'Dismantle XP Level Cutoff',
        'type' => 'int',
      ),
      5 => 
      array (
        'key' => 'MuscleStrainFactor',
        'label' => 'Muscle Strain Factor (B42)',
        'type' => 'float',
        'step' => '0.1',
      ),
      6 => 
      array (
        'key' => 'DiscomfortFactor',
        'label' => 'Armor/Clothing Discomfort (B42)',
        'type' => 'float',
        'step' => '0.1',
      ),
      7 => 
      array (
        'key' => 'WoundInfectionFactor',
        'label' => 'Wound Infection Severity (B42)',
        'type' => 'float',
        'step' => '0.1',
      ),
      8 => 
      array (
        'key' => 'SeeNotLearntRecipe',
        'label' => 'Preview Unlearned Station Recipes',
        'type' => 'bool',
      ),
      9 => 
      array (
        'key' => 'EasyClimbing',
        'label' => 'Easy Sheet-Rope Climbing',
        'type' => 'bool',
      ),
      10 => 
      array (
        'key' => 'BoneFracture',
        'label' => 'Bone Fractures',
        'type' => 'bool',
      ),
      11 => 
      array (
        'key' => 'MultiplierConfig.Global',
        'label' => 'Global XP Multiplier',
        'type' => 'float',
        'step' => '0.5',
      ),
      12 => 
      array (
        'key' => 'MultiplierConfig.GlobalToggle',
        'label' => 'Global Multiplier Applies to All Skills',
        'type' => 'bool',
      ),
      13 => 
      array (
        'key' => 'MultiplierConfig.Fitness',
        'label' => 'Fitness XP',
        'type' => 'float',
        'step' => '0.5',
      ),
      14 => 
      array (
        'key' => 'MultiplierConfig.Strength',
        'label' => 'Strength XP',
        'type' => 'float',
        'step' => '0.5',
      ),
      15 => 
      array (
        'key' => 'MultiplierConfig.Aiming',
        'label' => 'Aiming XP',
        'type' => 'float',
        'step' => '0.5',
      ),
      16 => 
      array (
        'key' => 'MultiplierConfig.Reloading',
        'label' => 'Reloading XP',
        'type' => 'float',
        'step' => '0.5',
      ),
      17 => 
      array (
        'key' => 'MultiplierConfig.Maintenance',
        'label' => 'Maintenance XP',
        'type' => 'float',
        'step' => '0.5',
      ),
      18 => 
      array (
        'key' => 'MultiplierConfig.Woodwork',
        'label' => 'Carpentry XP',
        'type' => 'float',
        'step' => '0.5',
      ),
      19 => 
      array (
        'key' => 'MultiplierConfig.Mechanics',
        'label' => 'Mechanics XP',
        'type' => 'float',
        'step' => '0.5',
      ),
      20 => 
      array (
        'key' => 'MultiplierConfig.MetalWelding',
        'label' => 'Metalworking XP',
        'type' => 'float',
        'step' => '0.5',
      ),
      21 => 
      array (
        'key' => 'MultiplierConfig.Blacksmith',
        'label' => 'Blacksmithing XP (B42)',
        'type' => 'float',
        'step' => '0.5',
      ),
      22 => 
      array (
        'key' => 'MultiplierConfig.Carving',
        'label' => 'Carving XP (B42)',
        'type' => 'float',
        'step' => '0.5',
      ),
      23 => 
      array (
        'key' => 'MultiplierConfig.FlintKnapping',
        'label' => 'Knapping XP (B42)',
        'type' => 'float',
        'step' => '0.5',
      ),
      24 => 
      array (
        'key' => 'MultiplierConfig.Masonry',
        'label' => 'Masonry XP (B42)',
        'type' => 'float',
        'step' => '0.5',
      ),
      25 => 
      array (
        'key' => 'MultiplierConfig.Pottery',
        'label' => 'Pottery XP (B42)',
        'type' => 'float',
        'step' => '0.5',
      ),
      26 => 
      array (
        'key' => 'MultiplierConfig.Glassmaking',
        'label' => 'Glassmaking XP (B42)',
        'type' => 'float',
        'step' => '0.5',
      ),
      27 => 
      array (
        'key' => 'MultiplierConfig.Husbandry',
        'label' => 'Animal Care XP (B42)',
        'type' => 'float',
        'step' => '0.5',
      ),
      28 => 
      array (
        'key' => 'MultiplierConfig.Butchering',
        'label' => 'Butchering XP (B42)',
        'type' => 'float',
        'step' => '0.5',
      ),
    ),
  ),
  'vehicles' => 
  array (
    'label' => 'Vehicles & Firearms',
    'fields' => 
    array (
      0 => 
      array (
        'key' => 'EnableVehicles',
        'label' => 'Enable Vehicles',
        'type' => 'bool',
      ),
      1 => 
      array (
        'key' => 'CarSpawnRate',
        'label' => 'Car Spawn Rate',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - None',
          2 => '2 - Very Low',
          3 => '3 - Low',
          4 => '4 - Normal',
          5 => '5 - High',
        ),
      ),
      2 => 
      array (
        'key' => 'ChanceHasGas',
        'label' => 'Chance Has Gas',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Low',
          2 => '2 - Normal',
          3 => '3 - High',
        ),
      ),
      3 => 
      array (
        'key' => 'InitialGas',
        'label' => 'Initial Gas Amount',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Very Low',
          2 => '2 - Low',
          3 => '3 - Normal',
          4 => '4 - High',
          5 => '5 - Very High',
          6 => '6 - Full',
        ),
      ),
      4 => 
      array (
        'key' => 'FuelStationGasInfinite',
        'label' => 'Infinite Fuel Stations',
        'type' => 'bool',
      ),
      5 => 
      array (
        'key' => 'CarGasConsumption',
        'label' => 'Gas Consumption Rate',
        'type' => 'float',
        'step' => '0.1',
      ),
      6 => 
      array (
        'key' => 'LockedCar',
        'label' => 'Locked Car Frequency',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Never',
          2 => '2 - Extremely Rare',
          3 => '3 - Rare',
          4 => '4 - Sometimes',
          5 => '5 - Often',
          6 => '6 - Very Often',
          7 => '7 - Always',
        ),
      ),
      7 => 
      array (
        'key' => 'CarGeneralCondition',
        'label' => 'General Condition',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Very Low',
          2 => '2 - Low',
          3 => '3 - Normal',
          4 => '4 - High',
          5 => '5 - Very High',
        ),
      ),
      8 => 
      array (
        'key' => 'CarDamageOnImpact',
        'label' => 'Damage on Impact',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Very Low',
          2 => '2 - Low',
          3 => '3 - Normal',
          4 => '4 - High',
          5 => '5 - Very High',
        ),
      ),
      9 => 
      array (
        'key' => 'DamageToPlayerFromHitByACar',
        'label' => 'Player Damage Hit by Car',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - None',
          2 => '2 - Low',
          3 => '3 - Normal',
          4 => '4 - High',
          5 => '5 - Very High',
        ),
      ),
      10 => 
      array (
        'key' => 'TrafficJam',
        'label' => 'Traffic Jams',
        'type' => 'bool',
      ),
      11 => 
      array (
        'key' => 'PlayerDamageFromCrash',
        'label' => 'Player Damage From Crash',
        'type' => 'bool',
      ),
      12 => 
      array (
        'key' => 'FirearmUseDamageChance',
        'label' => 'B42 Firearm Aiming Mode',
        'type' => 'select',
        'options' => 
        array (
          1 => '1 - Disabled',
          2 => '2 - Zombies Only',
          3 => '3 - All Targets',
        ),
      ),
      13 => 
      array (
        'key' => 'FirearmJamMultiplier',
        'label' => 'Firearm Jam Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
      14 => 
      array (
        'key' => 'FirearmNoiseMultiplier',
        'label' => 'Firearm Noise Multiplier',
        'type' => 'float',
        'step' => '0.1',
      ),
    ),
  ),
);
