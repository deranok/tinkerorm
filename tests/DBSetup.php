<?php
trait SetupDB {
  public $db;
  public $students;
  public $teachers;
  public $student_data;
  public $teacher_data;
  public $student_teacher_relns;
  public $student_teacher_reln_data;
  
  function setupDB() {
    $this->db = new DB(new DBCache(), new SqliteQueryBuilder(), new SqliteServiceProvider());
    $this->students = new Table(
      $this->db, 
      'students', 
      new Column('student_id', '', ['primary_key']),
      new Column('name', 'STRING', ['required']),
      new Column('takes_meal', 'BOOLEAN', ['default' => false]),
      new Column('takes_bus', 'BOOLEAN', ['default' => true]),
      new Column('dob', 'DATE'));
    
    $this->teachers = new Table (
      $this->db,
      'teachers',
      new Column('name'),
      new Column('salary', 'FLOAT')
    );
    
    $this->student_data = [
      ['name' => 'Student A', 'dob' => new DateTime("2004-01-01")],
      ['name' => 'Student B', 'dob' => new DateTime("2004-01-02"), 'takes_meal' => true],
      ['name' => 'Student C', 'dob' => new DateTime("2004-01-02"), 'takes_bus' => false],
      ['name' => 'Student D', 'dob' => new DateTime("2004-01-02")],
    ];
    
    $this->teacher_data = [
      ['name' => 'Teacher A', 'salary' => 2000],
      ['name' => 'Teacher B', 'salary' => 2800],
    ];
    
    $this->student_teacher_reln_data = [
      [$this->teachers, 1, $this->students, 1],
      [$this->teachers, 1, $this->students, 2],
      [$this->teachers, 2, $this->students, 2],
      [$this->teachers, 2, $this->students, 3],
      [$this->teachers, 2, $this->students, 4],
    ];
    
    $this->student_teacher_relns = new Relation($this->db, "student_teachers", $this->students, $this->teachers);
  }
}
?>
